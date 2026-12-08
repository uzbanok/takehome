# Host-side entrypoints: the host needs nothing but Docker, make and bash.

SHELL := /bin/bash
.DEFAULT_GOAL := help
.ONESHELL:

COMPOSE := docker compose -f .docker/compose.yaml
DEV     := $(COMPOSE) -f .docker/compose.override.yaml
PROD    := $(COMPOSE) -f .docker/compose.prod.yaml

# Export to recipe shells only the variables that carry a value (env vars or
# `make prod-up VAR=...` overrides). GNU Make exports variables listed in a
# bare `export` as EMPTY strings when they are unset, and an empty shell var
# beats .docker/.env during Compose interpolation — ${WEB_PORT:-80} then
# collapses to its 80 fallback instead of the .env value.
_exportable := PROJECT_NAME HOST_UID HOST_GID DATABASE_URL APP_SECRET APP_URL WEB_PORT MANTICORE_HTTP_PORT FORCE
$(foreach v,$(_exportable),$(if $(strip $($v)),$(eval export $(v))))

.PHONY: help setup up down logs prod-up prod-down openapi-lint

help: ## List available targets
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | \
	    awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-10s\033[0m %s\n", $$1, $$2}'

setup: ## Create .docker/.env from .env.template (asks questions; FORCE=1 overwrites)
	@set -euo pipefail
	if [[ -f .docker/.env && "$${FORCE:-}" != "1" ]]; then
	    echo "error: .docker/.env already exists." >&2
	    echo "       Delete it first, or run: make setup FORCE=1" >&2
	    exit 1
	fi
	prompt() {
	    local var=$$1 label=$$2 def=$$3 answer=''
	    if [[ -z "$${!var:-}" ]]; then
	        read -rp "$$label [$$def]: " answer || true
	        printf -v "$$var" '%s' "$${answer:-$$def}"
	    fi
	}
	prompt PROJECT_NAME 'Project name' "$$(basename "$$PWD")"
	prompt HOST_UID    'Host UID'     "$$(id -u)"
	prompt HOST_GID    'Host GID'     "$$(id -g)"
	prompt DATABASE_URL 'DATABASE_URL' 'sqlite:///:memory:'
	prompt APP_SECRET  'APP_SECRET'   "$$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
	prompt APP_URL     'Application URL (scheme://host, no port, no trailing slash)' 'http://127.0.0.1'
	prompt WEB_PORT    'Web port on the host machine' '8080'
	prompt MANTICORE_HTTP_PORT 'Manticore HTTP port on the host machine' '9308'
	APP_URL=$${APP_URL%/}
	esc() { sed -e 's/[\\/&]/\\&/g' <<< "$$1"; }
	sed \
	    -e "s|{{PROJECT_NAME}}|$$(esc "$$PROJECT_NAME")|g" \
	    -e "s|{{HOST_UID}}|$$(esc "$$HOST_UID")|g" \
	    -e "s|{{HOST_GID}}|$$(esc "$$HOST_GID")|g" \
	    -e "s|{{DATABASE_URL}}|$$(esc "$$DATABASE_URL")|g" \
	    -e "s|{{APP_SECRET}}|$$(esc "$$APP_SECRET")|g" \
	    -e "s|{{APP_URL}}|$$(esc "$$APP_URL")|g" \
	    -e "s|{{WEB_PORT}}|$$(esc "$$WEB_PORT")|g" \
	    -e "s|{{MANTICORE_HTTP_PORT}}|$$(esc "$$MANTICORE_HTTP_PORT")|g" \
	    .docker/.env.template > .docker/.env
	sed \
	    -e "s|{{APP_URL}}|$$(esc "$$APP_URL")|g" \
	    -e "s|{{WEB_PORT}}|$$(esc "$$WEB_PORT")|g" \
	    app/src/Api/Order/Soap/orders.wsdl.template > app/src/Api/Order/Soap/orders.wsdl
	sed \
	    -e "s|{{APP_URL}}|$$(esc "$$APP_URL")|g" \
	    -e "s|{{WEB_PORT}}|$$(esc "$$WEB_PORT")|g" \
	    openapi.yaml.template > openapi.yaml
	echo "Wrote .docker/.env (project '$$PROJECT_NAME', uid $$HOST_UID, gid $$HOST_GID)"
	echo "Wrote app/src/Api/Order/Soap/orders.wsdl (SOAP address $$APP_URL:$$WEB_PORT/api/orders/soap)"
	echo "Wrote openapi.yaml (OpenAPI server $$APP_URL:$$WEB_PORT)"

up: ## Start the dev stack (builds images)
	$(DEV) up -d --build

down: ## Stop the dev stack
	$(DEV) down

logs: ## Tail dev stack logs
	$(DEV) logs -f

prod-up: ## Build and start the prod stack (host port from WEB_PORT in .docker/.env)
	$(PROD) up -d --build

prod-down: ## Stop the prod stack
	$(PROD) down

openapi-lint: ## Lint openapi.yaml with the Redocly CLI (in Docker)
	bin/openapi-lint
