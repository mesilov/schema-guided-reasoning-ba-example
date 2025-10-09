#!/usr/bin/env make

export COMPOSE_HTTP_TIMEOUT=120
export DOCKER_CLIENT_TIMEOUT=120
export COMPOSE_BAKE=true

# Export current user's UID and GID to be used by Docker for correct file permissions
export UID=$(shell id -u)
export GID=$(shell id -g)

# Default Docker commands, can be overridden if needed (different setups, old docker-compose, CI quirks, etc.)
DOCKER?=docker
DOCKER_COMPOSE?=docker compose

# Makefile quality-of-life improvements:
# - Default goal = help
# - Cleaner output (no Entering/Leaving directory noise)
.DEFAULT_GOAL := help
MAKEFLAGS += --no-print-directory

# - Export all vars for easier scripting
# - Set project root path
.EXPORT_ALL_VARIABLES:
ROOT_DIR := $(shell pwd)

%:
	@: # silence

help:
	@echo "-------------------------------------------------------------------------"
	@echo "                   SGR example                                           "
	@echo "-------------------------------------------------------------------------"
	@echo ""
	@echo "🐳 Work with application containers"
	@echo "docker-build               - build containers"
	@echo "docker-up                  - run docker"
	@echo "docker-down                - stop docker"
	@echo "docker-restart             - restart all containers"
	@echo ""
	@echo "📦 Work with composer"
	@echo "composer-install           - install dependencies from composer"
	@echo "composer-update            - update dependencies from composer"
	@echo "composer-dumpautoload      - regenerate composer autoload file"
	@echo "composer                   - run composer and pass arguments"
	@echo ""

	@echo ""

# Load environment variables from .env.local if it exists
ifneq (,$(wildcard .env.local))
    include .env.local
    export
endif

# work with docker
.PHONY: docker-build
docker-build:
	$(DOCKER_COMPOSE) build

.PHONY: docker-up
docker-up:
	$(DOCKER_COMPOSE) up -d

.PHONY: docker-down
docker-down:
	$(DOCKER_COMPOSE) down --remove-orphans

.PHONY: docker-restart
docker-restart: docker-down docker-up

# work with composer
.PHONY: composer-install
composer-install:
	$(DOCKER_COMPOSE) run --rm php-cli composer install

.PHONY: composer-update
composer-update:
	$(DOCKER_COMPOSE) run --rm php-cli composer update

.PHONY: composer-dumpautoload
composer-dumpautoload:
	$(DOCKER_COMPOSE) run --rm php-cli composer dumpautoload
# call composer with any parameters
# make composer install
# make composer "install --no-dev"
.PHONY: composer
composer:
	$(DOCKER_COMPOSE) run --rm php-cli composer $(filter-out $@,$(MAKECMDGOALS))

.PHONY: simple-example
simple-example:
	$(DOCKER_COMPOSE) run --rm php-cli php bin/console app:simple-assistant