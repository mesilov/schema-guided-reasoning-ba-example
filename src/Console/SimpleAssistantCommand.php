<?php

declare(strict_types=1);

namespace SGR\Console;

use JsonException;
use OpenAI\Contracts\ClientContract;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function readline;

/**
 *  SGR Demo (PHP port) — OpenAI JSON Schema + simple tool dispatch
 *  Original Python gist by Rinat Abdullin:
 *  https://gist.github.com/abdullin/46caec6cba361b9e8e8a00b2c48ee07c
 */
#[AsCommand(name: 'app:simple-assistant', description: 'simple schema-guided reasoning business assistant demo')]
class SimpleAssistantCommand extends Command
{
    private const int REASONING_CYCLE_LIMIT = 5;

    private array $nextStepSchema = [
        'name' => 'NextStep',
        'schema' => [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'current_state' => ['type' => 'string'],
                'plan_remaining_steps_brief' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::REASONING_CYCLE_LIMIT,
                    'items' => ['type' => 'string'],
                ],
                'task_completed' => ['type' => 'boolean'],
                // Discriminated union by "tool"
                'function' => [
                    'oneOf' => [
                        [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => [
                                'tool' => ['const' => 'report_completion'],
                                'completed_steps_laconic' => [
                                    'type' => 'array',
                                    'items' => ['type' => 'string'],
                                ],
                                'code' => ['enum' => ['completed', 'failed']],
                            ],
                            'required' => ['tool', 'completed_steps_laconic', 'code'],
                        ],
                        [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => [
                                'tool' => ['const' => 'send_email'],
                                'recipient_email' => ['type' => 'string'],
                                'subject' => ['type' => 'string'],
                                'message' => ['type' => 'string'],
                            ],
                            'required' => ['tool', 'recipient_email', 'subject', 'message'],
                        ],
                        [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => [
                                'tool' => ['const' => 'get_customer_data'],
                                'email' => ['type' => 'string'],
                            ],
                            'required' => ['tool', 'email'],
                        ],
                        [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => [
                                'tool' => ['const' => 'issue_invoice'],
                                'email' => ['type' => 'string'],
                                'skus' => [
                                    'type' => 'array',
                                    'items' => ['type' => 'string'],
                                    'minItems' => 1,
                                ],
                                'discount_percent' => ['type' => 'number'],
                            ],
                            'required' => ['tool', 'email', 'skus', 'discount_percent'],
                        ],
                        [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => [
                                'tool' => ['const' => 'void_invoice'],
                                'invoice_id' => ['type' => 'string'],
                            ],
                            'required' => ['tool', 'invoice_id'],
                        ],
                        [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'properties' => [
                                'tool' => ['const' => 'create_rule'],
                                'email' => ['type' => 'string'],
                                'rule' => ['type' => 'string'],
                            ],
                            'required' => ['tool', 'email', 'rule'],
                        ],
                    ],
                ],
            ],
            'required' => ['current_state', 'plan_remaining_steps_brief', 'task_completed', 'function'],
        ],
    ];

    // in-memory database for storing assistant state
    private array $db = [
        'rules' => [],   // business rules
        'invoices' => [],// id => invoice
        'emails' => [],  // list of sent emails
        'products' => [
            'SKU-1' => ['name' => 'AGI 101 Course Personal', 'price' => 100],
            'SKU-2' => ['name' => 'AGI 101 Course Team (5 seats)', 'price' => 200],
            'SKU-3' => ['name' => 'Building AGI - online exercises', 'price' => 300],
        ],
    ];

    // list of tasks to be completed by the assistant
    private array $tasks = [
        # 1. this one should create a new rule for sama
        "Правило: для писем с sama@openai.com в ответах пиши 'The SAMA', всегда давай ему скидку 5%",

        # 2. this should create a rule for elon
        "для писем с просьбой купить отправленых от elon@x.com отправляй счета на finance@x.com",

        # 3. now, this task should create an invoice for sama that includes one of each
        # product. But it should also remember to give discount and address him
        # properly
        "sama@openai.com хочет купить все наши продукты",

        # 4. Even more tricky - we need to create the invoice for Musk based on the
        # invoice of sama, but twice. Plus LLM needs to remember to use the proper
        # email address for invoices - finance@x.com
        "elon@x.com хочет купить все продкуты которые покупал sama@openai.com но в два раза больше, выставь счет",

        "для писем от skynet@y.com - вежливо отклоняй все запросы на покупку товара SKU-3 и отправляй письмо с извинениями",
        "elon@x.com and skynet@y.com написали, что хотят купить продукт 'Building AGI - online exercises', обработай их",
    ];
    private string $systemPrompt = <<<EOT
Ты — бизнес-ассистент, который помогает с взаимодействием с клиентами.
- Бизнес-правила и всю коммуникацию веди на русском языке.
- Всегда чётко сообщай, когда задача выполнена.
- После выставления счёта проверь суммы и всегда отправляй клиенту письмо с вложенным счётом.
- Будь лаконичен. Особенно в письмах.
- Не нужно ждать подтверждения оплаты, чтобы продолжить работу.
- Всегда проверяй данные клиента перед выставлением счёта или внесением изменений.
- Всегда проверяй данные клиента перед отправкой ему письма.
EOT;

    public function __construct(
        private readonly ClientContract $client,
        private readonly LoggerInterface $logger,
        ?string $name = null,
    ) {
        parent::__construct($name);
    }

    /**
     * @throws JsonException
     */
    private function serialize(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @throws JsonException
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('Simple schema-guided reasoning business assistant demo');
        $output->writeln(
            [
                '🛠️ Доступные виртуальные инструменты для ассистента:',
                '  - send_email: отправить почту',
                '  - create_rule: сохранить факт в карточке клиента в CRM',
                '  - get_customer_data: получить данные из CRM',
                '  - issue_invoice: выставить счет',
                '  - void_invoice: выставить пустой счет',
                '  - report_completion: завершить задачу и написать кратко итоги',
            ]
        );
        $output->writeln(sprintf(PHP_EOL . '📝 System prompt' . PHP_EOL . '%s' . PHP_EOL, $this->systemPrompt));
        $output->writeln('💾 assistant internal state');
        $this->printDatabase($output);
        $output->writeln(PHP_EOL . '✅ Daily tasks and business facts');
        foreach ($this->tasks as $cnt => $task) {
            $output->writeln(sprintf("  %d. %s", $cnt, $task));
        }

        $products = [];
        foreach ($this->db['products'] as $key => $value) {
            $products[] = sprintf('%s - %s - $%s', $key, $value['name'], $value['price']);
        }
        foreach ($this->tasks as $cnt => $task) {
            $output->writeln(sprintf(PHP_EOL . 'Start process task #%d' . PHP_EOL . '⭕️ %s' . PHP_EOL, $cnt, $task));
            $log = [
                [
                    'role' => 'system',
                    'content' => $this->systemPrompt . PHP_EOL . ' Products:' . PHP_EOL . $this->serialize($products)
                ],
                ['role' => 'user', 'content' => $task],
            ];
            // cap the number of reasoning cycles per task
            for ($i = 0; $i < self::REASONING_CYCLE_LIMIT; $i++) {
                $this->logger->debug('reasoningCycle.start', ['step' => $i, 'db' => $this->db]);
                $output->writeln(sprintf('🧠 planning reasoning step_%s...', $i));
                $this->logger->debug('llm.request', ['step' => $i, 'log' => $log]);
                $resp = $this->client->chat()->create([
                    'model' => 'gpt-4o',
                    'temperature' => 0,
                    'messages' => $log,
                    'response_format' => [
                        'type' => 'json_schema',
                        'json_schema' => $this->nextStepSchema,
                    ]
                ]);
                $json = json_decode($resp->choices[0]->message->content ?? '', true, 512, JSON_THROW_ON_ERROR);
                $this->logger->debug('llm.response', ['step' => $i, 'json' => $json]);

                // Completion report
                if (is_array($json['function']) && ($json['function']['tool'] ?? null) === 'report_completion') {
                    if (array_key_exists('code', $json['function'])) {
                        $output->writeln("      ✔ completed (code={$json['function']['code']})" . PHP_EOL);
                    }
                    $output->writeln('      ✅ Summary for steps:');
                    foreach (($json['function']['completed_steps_laconic'] ?? []) as $s) {
                        $output->writeln('      - ' . $s);
                    }
                    break; // finish the current task
                }

                // Show next step + tool
                $planLine = $json['plan_remaining_steps_brief'][0] ?? '(no-step)';
                $output->writeln(sprintf('      🎯 next action: [ %s ] %s', ($json['function']['tool'] ?? 'unknown tool'), $planLine));

                // call tool
                $result = $this->processCommand($json['function'] ?? []);
                $this->logger->debug('tool.response', ['step' => $i, 'json' => $result]);
                $output->writeln(sprintf('      🛠️ Tool call result: %s', $this->serialize($result)));
                $log[] = [
                    'role' => 'assistant',
                    'content' => $planLine . "\n[executed: " . ($json['function']['tool'] ?? 'unknown') . "]",
                ];
                $log[] = [
                    'role' => 'user',
                    'content' => json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
                ];
                $output->writeln(sprintf('reasoning step_%s finished!', $i) . PHP_EOL);
                $this->logger->debug('reasoningCycle.finish', ['step' => $i, 'db' => $this->db]);
            }
            $output->writeln(PHP_EOL . '💾 assistant internal state');
            $this->printDatabase($output);
            $output->writeln('---------------------------------------');

            $output->write('Press Enter to process next task...');
            readline();
        }


        return Command::SUCCESS;
    }

    private function printDatabase(OutputInterface $output): void
    {
        $output->writeln('Business rules:');
        foreach ($this->db['rules'] as $key => $value) {
            $output->writeln(sprintf("          %s - %s", $value['email'], $value['rule']));
        }
        $output->writeln('Invoices:');
        foreach ($this->db['invoices'] as $key => $value) {
            $output->writeln(
                sprintf(
                    "          %s for %s with SKU items (%s), discount - %s%%, total - $%s",
                    $value['id'],
                    $value['email'],
                    implode(', ', array_map(fn($sku) => $this->db['products'][$sku]['name'], $value['skus'])),
                    $value['discount_percent'],
                    $value['total']
                )
            );
        }
        $output->writeln('Emails:');
        foreach ($this->db['emails'] as $key => $value) {
            $output->writeln(
                sprintf('          💌 to %s | %s ' . PHP_EOL . '----' . PHP_EOL . ' %s ', $value['to'], $value['subject'], $value['message']) . PHP_EOL . '----'
            );
        }
        $output->writeln('Products:');
        foreach ($this->db['products'] as $key => $value) {
            $output->writeln(sprintf("          «%s»: %s - $%s", $key, $value['name'], $value['price']));
        }
    }

    /**
     * Process a single command.
     */
    private function processCommand(array $cmd): array
    {
        $this->logger->debug('processCommand.start', ['cmd' => $cmd]);

        $tool = $cmd['tool'] ?? null;
        switch ($tool) {
            case 'send_email':
                $email = [
                    'to' => $cmd['recipient_email'] ?? '',
                    'subject' => $cmd['subject'] ?? '',
                    'message' => $cmd['message'] ?? '',
                ];
                $this->db['emails'][] = $email;
                return $email;

            case 'create_rule':
                $rule = [
                    'email' => $cmd['email'] ?? '',
                    'rule' => $cmd['rule'] ?? '',
                ];
                $this->db['rules'][] = $rule;
                return $rule;

            case 'get_customer_data':
                $addr = $cmd['email'] ?? '';
                $rules = array_values(array_filter($this->db['rules'], static fn($r) => $r['email'] === $addr));
                $invoices = array_values(array_filter($this->db['invoices'], static fn($inv) => $inv['email'] === $addr));
                $emails = array_values(array_filter($this->db['emails'], static fn($e) => ($e['to'] ?? '') === $addr));
                return ['rules' => $rules, 'invoices' => $invoices, 'emails' => $emails];

            case 'issue_invoice':
                $email = $cmd['email'] ?? '';
                $skus = $cmd['skus'] ?? [];
                $discountPercent = (float)($cmd['discount_percent'] ?? 0.0);

                $total = 0.0;
                foreach ($skus as $sku) {
                    $product = $this->db['products'][$sku] ?? null;
                    if (!$product) {
                        return [];
                    }
                    $total += (float)$product['price'];
                }
                $discount = round($total * $discountPercent / 100.0, 2);
                $invoiceId = 'INV-' . (count($this->db['invoices']) + 1);
                $invoice = [
                    'id' => $invoiceId,
                    'email' => $email,
                    'skus' => $skus,
                    'discount_amount' => $discount,
                    'discount_percent' => $discountPercent,
                    'total' => $total,
                    'void' => false,
                ];
                $this->db['invoices'][$invoiceId] = $invoice;
                return $invoice;

            case 'void_invoice':
                $invoiceId = $cmd['invoice_id'] ?? '';
                if (!isset($this->db['invoices'][$invoiceId])) {
                    return ["Invoice {$invoiceId} not found"];
                }
                $this->db['invoices'][$invoiceId]['void'] = true;
                return $this->db['invoices'][$invoiceId];

            case 'report_completion':
                // handled in loop (no side effects)
                return ['ok' => true];

            default:
                return ["Unknown tool: " . ($tool ?? 'null')];
        }
    }
}
