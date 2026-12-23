SHELL := /bin/bash

# Include variales from .env file
ifneq (,$(wildcard ./.env))
    include .env
    export
endif

### DOCKER ###
# Docker compose command
DOCKER_COMPOSE=docker compose
DOCKER_COMPOSE_PROD = docker compose -f docker-compose.yml -f docker-compose.prod.yml
DOCKER_COMPOSE_CI=docker compose -f docker-compose.ci.yml
DOCKER_COMPOSE_KUBE=docker-compose --env-file frontend/.env.kube -f docker-compose.kube.yml # use docker compose in local

DB_BACKUP_DIR ?= ./backups
DB_BACKUP_FILE ?= local-$(shell date +%Y%m%d-%H%M%S).dump

show-config:
	$(DOCKER_COMPOSE) config

build:
	$(DOCKER_COMPOSE) build

prod-build:
	$(DOCKER_COMPOSE_PROD) build

up:
	$(DOCKER_COMPOSE) up -d

prod-up:
	$(DOCKER_COMPOSE_PROD) up -d

stop:
	$(DOCKER_COMPOSE) stop

prod-stop:
	$(DOCKER_COMPOSE_PROD) stop

restart:
	$(DOCKER_COMPOSE) restart

composer-install:
	$(DOCKER_COMPOSE) run --rm backend composer install

migrate:
	bin/artisan migrate

#LOGS
laravel-log:
	$(DOCKER_COMPOSE) exec backend /bin/sh -c "tail -n 300 -f /app/storage/logs/laravel.log"

backend-log:
	docker logs --follow $$(docker compose ps --quiet backend)

postgres-log:
	docker logs --follow $$(docker compose ps --quiet db)

nextjs-log:
	docker logs --tail 100 -f $$(docker compose ps --quiet frontend)

# Target to run the backend in the background ('-l' -> Use a Login Shell to be able to use profile.d scripts)
sh-backend:
	$(DOCKER_COMPOSE) exec -u root -w /app backend /bin/bash

sh-cron:
	$(DOCKER_COMPOSE) exec -u root -w /app cron /bin/bash

sh-frontend:
	$(DOCKER_COMPOSE) exec frontend /bin/sh -l

sh-db:
	$(DOCKER_COMPOSE) exec db /bin/sh

clear-cache:
	# config:clear - clear the config cache
	# cache:clear - clear application cache
	# route:clear - clear route cache
	# view:clear - clear all compiled view files
	bin/artisan config:clear && \
	bin/artisan cache:clear && \
	bin/artisan route:clear && \
	bin/artisan view:clear

backend-test:
	bin/artisan test
	
testo:
	bin/artisan test tests/Feature/Dropshipping/RetryOrDeleteFailedProductEnrichmentActionTest.php

phpcs:
	$(DOCKER_COMPOSE) exec backend ./vendor/bin/phpcs

# phpcbf:
# 	$(DOCKER_COMPOSE) exec backend ./vendor/bin/phpcbf

lint:
	$(DOCKER_COMPOSE) exec frontend /bin/sh -c "npm run lint"

type-check:
	$(DOCKER_COMPOSE) exec frontend /bin/sh -c "npm run type-check"

check-release: backend-test lint type-check phpcs

docker-ai-worker-token:
	docker compose exec -T backend php artisan tinker --execute="\
	\$$user = \App\Models\User::firstOrCreate(\
		['email' => 'ai-worker@local'], \
		['name' => 'AI Worker', 'password' => \Illuminate\Support\Facades\Hash::make(\Illuminate\Support\Str::random(32))]\
	); \
	echo \$$user->createToken('ai-worker-token')->plainTextToken . PHP_EOL;"

# Export PostgreSQL database in custom format
db-export:
	@mkdir -p "$(DB_BACKUP_DIR)"
	$(DOCKER_COMPOSE) exec -T db sh -c \
		'pg_dump -Fc --no-owner --no-privileges -U "$$POSTGRES_USER" "$$POSTGRES_DB"' \
		> "$(DB_BACKUP_DIR)/$(DB_BACKUP_FILE)"
	@echo "Database backup created: $(DB_BACKUP_DIR)/$(DB_BACKUP_FILE)"

# Import PostgreSQL custom-format dump
# make db-import DB_DUMP=./backups/production.dump
db-import:
	@test -f "$(DB_DUMP)" || (echo "Dump not found: $(DB_DUMP)" && exit 1)
	$(DOCKER_COMPOSE) exec -T db sh -c \
		'pg_restore --clean --if-exists --no-owner --no-privileges --single-transaction -U "$$POSTGRES_USER" -d "$$POSTGRES_DB"' \
		< "$(DB_DUMP)"

# Import gzipped PostgreSQL SQL dump (from production)
# make db-import-gz DB_DUMP=./backups/db-2026-11-05.sql.gz
db-import-gz:
	@test -f "$(DB_DUMP)" || (echo "Dump not found: $(DB_DUMP)" && exit 1)
	$(DOCKER_COMPOSE) exec -T db sh -c '\
		set -e; \
		psql -v ON_ERROR_STOP=1 -U "$$POSTGRES_USER" -d postgres \
			-c "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '\''$$POSTGRES_DB'\'' AND pid <> pg_backend_pid()"; \
		psql -v ON_ERROR_STOP=1 -U "$$POSTGRES_USER" -d postgres \
			-c "DROP DATABASE IF EXISTS \"$$POSTGRES_DB\""; \
		psql -v ON_ERROR_STOP=1 -U "$$POSTGRES_USER" -d postgres \
			-c "CREATE DATABASE \"$$POSTGRES_DB\" OWNER \"$$POSTGRES_USER\""; \
	'
	gunzip -c "$(DB_DUMP)" | $(DOCKER_COMPOSE) exec -T db sh -c \
		'psql -v ON_ERROR_STOP=1 -U "$$POSTGRES_USER" -d "$$POSTGRES_DB"'

#################################################################
#####                  #continuous integration              #####
#################################################################
ci-up-build:
	$(DOCKER_COMPOSE_CI) up -d --build --pull always

ci-up:
	$(DOCKER_COMPOSE_CI) up -d

ci-migrate:
	$(DOCKER_COMPOSE_CI) exec -T backend-ci /bin/sh -c "php artisan migrate"

ci-test:
	$(DOCKER_COMPOSE_CI) exec -T backend-ci /bin/sh -c "php artisan test"

ci-lint:
	$(DOCKER_COMPOSE_CI) exec -T frontend-ci npm run lint

ci-type-check:
	$(DOCKER_COMPOSE_CI) exec -T frontend-ci /bin/sh -c "npm run type-check"

ci-test-npm-build:
	$(DOCKER_COMPOSE_CI) exec -T frontend-ci npm run build

ci-down:
	$(DOCKER_COMPOSE_CI) down -v

ci-stop:
	$(DOCKER_COMPOSE_CI) stop

ci-backend-sh:
	$(DOCKER_COMPOSE_CI) exec -u root -w /app backend-ci /bin/sh -l

ci-frontend-sh:
	$(DOCKER_COMPOSE_CI) exec frontend-ci /bin/sh -l

#################################################################
#####                   #kubernetes                         #####
#################################################################
RELEASE=ds
VERSION := $(shell grep '^appVersion:' helm/Chart.yaml | awk '{print $$2}' | tr -d '"')

# KUBECTL START
kube-build:
	VERSION=$(VERSION) $(DOCKER_COMPOSE_KUBE) build --no-cache

create-namespace:
	@ bin/kctl create namespace $(KUBE_NAMESPACE)

backend-pod:
	@ export BACKEND_POD_NAME=$(shell bin/kctl get pods --template '{{range .items}}{{.metadata.name}}{{end}}' --selector=app=ds-backend); \
	if [ "$$BACKEND_POD_NAME" = "" ]; then echo "\e[1;31mBACKEND Pod not exist!\e[0m"; else bin/kctl exec -ti $$BACKEND_POD_NAME -- sh; fi

frontend-pod:
	@ export FRONTEND_POD_NAME=$(shell bin/kctl get pods --template '{{range .items}}{{.metadata.name}}{{end}}' --selector=app=ds-frontend); \
	if [ "$$FRONTEND_POD_NAME" = "" ]; then echo "\e[1;31mFRONTEND Pod not exist!\e[0m"; else bin/kctl exec -ti $$FRONTEND_POD_NAME -- sh; fi

queue-pod:
	@ export QUEUE_POD_NAME=$(shell bin/kctl get pods --template '{{range .items}}{{.metadata.name}}{{end}}' --selector=app=ds-queue); \
	if [ "$$QUEUE_POD_NAME" = "" ]; then echo "\e[1;31mQUEUE Pod not exist!\e[0m"; else bin/kctl exec -ti $$QUEUE_POD_NAME -- sh; fi

cron-pod:
	@ export CRON_POD_NAME=$(shell bin/kctl get pods --template '{{range .items}}{{.metadata.name}}{{end}}' --selector=app=ds-cron); \
	if [ "$$CRON_POD_NAME" = "" ]; then echo "\e[1;31mCRON Pod not exist!\e[0m"; else bin/kctl exec -ti $$CRON_POD_NAME -- sh; fi

opensearch-pod:
	@ export OPENSEARCH_POD_NAME=$(shell bin/kctl get pods --selector=app=$(RELEASE)-opensearch -o jsonpath='{.items[0].metadata.name}'); \
	if [ "$$OPENSEARCH_POD_NAME" = "" ]; then echo "\e[1;31mOPENSEARCH Pod does not exist!\e[0m"; else bin/kctl exec -ti $$OPENSEARCH_POD_NAME -- sh; fi

# can be accessed without kubernetes running pods
sh-backend-image:
	docker run --rm -it --entrypoint sh localhost:32000/ds-backend:0.0.1

pods:
	@ bin/kctl get pods

port-forward:
	@ bin/kctl port-forward svc/$(RELEASE)-frontend-service 3000:3000

port-db-forward:
	@ bin/kctl port-forward svc/$(RELEASE)-db 5432:5432

describe-backend:
	@ bin/kctl describe pod $(RELEASE)-backend

describe-frontend:
	@ bin/kctl describe pod $(RELEASE)-frontend

describe-db:
	@ bin/kctl describe pod $(RELEASE)-db

describe-redis:
	@ bin/kctl describe pod $(RELEASE)-redis

describe-queue:
	@ bin/kctl describe pod $(RELEASE)-queue

describe-cron:
	@ bin/kctl describe pod $(RELEASE)-cron

describe-opensearch:
	@ bin/kctl describe pod $(RELEASE)-opensearch

describe-migration:
	@ bin/kctl describe pod $(RELEASE)-migration

describe-be-secrets:
	@bin/kctl describe secret $(RELEASE)-be-secrets

describe-fe-secrets:
	@bin/kctl describe secret $(RELEASE)-fe-secret

describe-backend-service:
	@ bin/kctl describe services $(RELEASE)-backend-service

describe-frontend-service:
	@ bin/kctl describe services $(RELEASE)-frontend-service

describe-opensearch-service:
	@ bin/kctl describe service $(RELEASE)-opensearch-service

describe-ingress:
	@ bin/kctl describe ingress $(RELEASE)-ingress

describe-cert:
	@ bin/kctl describe certificate $(RELEASE)-certificate-secret

describe-challenge:
	@ bin/kctl describe challenge $(RELEASE)-certificate-secret

kube-namespaces:
	@ bin/kctl get namespaces

get-services:
	@ bin/kctl get svc

get-pv:
	@ bin/kctl get pv

get-pvc:
	@ bin/kctl get pvc

get-all:
	@ echo "~~~~~~~~~~~~ PODS ~~~~~~~~~~~~"
	@ bin/kctl get pods
	@ echo "~~~~~~~~~~~~ SERVICES ~~~~~~~~~~~~"
	@ bin/kctl get svc
# 	@ echo "~~~~~~~~~~~~ PV ~~~~~~~~~~~~"
# 	@ bin/kctl get pv
	@ echo "~~~~~~~~~~~~ PVC ~~~~~~~~~~~~"
	@ bin/kctl get pvc
	@ echo "~~~~~~~~~~~~ JOBS ~~~~~~~~~~~~"
	@ bin/kctl get jobs
	@ echo "~~~~~~~~~~~~ INGRESS ~~~~~~~~~~~~"
	@ bin/kctl get ingress
	@ echo "~~~~~~~~~~~~ CERTIFICATE ~~~~~~~~~~~~"
	@ bin/kctl get certificate
	@ echo "~~~~~~~~~~~~ SECRETS ~~~~~~~~~~~~"
	@ bin/kctl get secrets

svc-backend:
	@ bin/kctl get svc $(RELEASE)-backend-service -o yaml

svc-frontend:
	@ bin/kctl get svc $(RELEASE)-frontend-service -o yaml

svc-db:
	@ bin/kctl get svc $(RELEASE)-db -o yaml

svc-redis:
	@ bin/kctl get svc $(RELEASE)-redis -o yaml

svc-opensearch:
	@ bin/kctl get svc $(RELEASE)-opensearch-service -o yaml

log-backend:
	@ export BACKEND_POD_NAME=$(shell bin/kctl get pods --template '{{range .items}}{{.metadata.name}}{{end}}' --selector=app=ds-backend); \
	bin/kctl logs -f $$BACKEND_POD_NAME

log-laravel:
	@ export BACKEND_POD_NAME=$(shell bin/kctl get pods --template '{{range .items}}{{.metadata.name}}{{end}}' --selector=app=ds-backend); \
	bin/kctl exec -ti $$BACKEND_POD_NAME -- sh -c "tail -n 300 -f /app/storage/logs/laravel.log"

log-frontend:
	@ export FRONTEND_POD_NAME=$(shell bin/kctl get pods --template '{{range .items}}{{.metadata.name}}{{end}}' --selector=app=ds-frontend); \
	bin/kctl logs -f $$FRONTEND_POD_NAME

log-cron:
	@ export CRON_POD_NAME=$(shell bin/kctl get pods --selector=app=$(RELEASE)-cron -o jsonpath='{.items[0].metadata.name}'); \
	if [ "$$CRON_POD_NAME" = "" ]; then echo "\e[1;31mCRON Pod does not exist!\e[0m"; else bin/kctl logs -f $$CRON_POD_NAME; fi

log-cron-previous:
	@ export CRON_POD_NAME=$(shell bin/kctl get pods --selector=app=$(RELEASE)-cron -o jsonpath='{.items[0].metadata.name}'); \
	if [ "$$CRON_POD_NAME" = "" ]; then echo "\e[1;31mCRON Pod does not exist!\e[0m"; else bin/kctl logs $$CRON_POD_NAME --previous; fi

log-opensearch:
	@ export OPENSEARCH_POD_NAME=$(shell bin/kctl get pods --selector=app=$(RELEASE)-opensearch -o jsonpath='{.items[0].metadata.name}'); \
	if [ "$$OPENSEARCH_POD_NAME" = "" ]; then echo "\e[1;31mOPENSEARCH Pod does not exist!\e[0m"; else bin/kctl logs -f $$OPENSEARCH_POD_NAME; fi

get-jobs:
	@ bin/kctl get jobs

delete-migration-job:
	@ bin/kctl delete job $(RELEASE)-migration

# just to help create command in cli
get-log:
	@ bin/kctl logs $(RELEASE)-migration-d4sxv

get-secrets:
	@ bin/kctl get secrets

get-ingress:
	@ bin/kctl get ingress

get-cert:
	@ bin/kctl get certificate

create-be-env-secrets:
	@ bin/kctl create secret generic $(RELEASE)-be-secrets --from-env-file=backend/.env.kube --dry-run=client -o yaml | bin/kctl apply -f -

create-fe-env-secrets:
	@ bin/kctl create secret generic $(RELEASE)-fe-secrets --from-env-file=frontend/.env.kube --dry-run=client -o yaml | bin/kctl apply -f -

# create basic auth from auth file that should be created with command `htpasswd -c auth admin` (install before run `sudo apt install apache2-utils`)
create-basic-auth-secret:
	@ bin/kctl create secret generic $(RELEASE)-basic-auth \
		--from-file=auth \
		--dry-run=client -o yaml | bin/kctl apply -f -

ai-worker-token:
	@bin/kctl exec -it $$(bin/kctl get pods --selector=app=$(RELEASE)-backend -o jsonpath='{.items[0].metadata.name}') -- \
		php artisan tinker --execute="\
		\$$user = \App\Models\User::firstOrCreate(\
			['email' => 'ai-worker@local'], \
			['name' => 'AI Worker', 'password' => \Illuminate\Support\Facades\Hash::make(\Illuminate\Support\Str::random(32))]\
		); \
		echo \$$user->createToken('ai-worker-token')->plainTextToken . PHP_EOL;"

check-backend-php-security:
	@BACKEND_POD_NAME=$$(bin/kctl get pods --template '{{range .items}}{{.metadata.name}}{{end}}' --selector=app=ds-backend); \
	if [ "$$BACKEND_POD_NAME" = "" ]; then \
		echo "\e[1;31mBACKEND Pod not exist!\e[0m"; \
	else \
		echo "Checking PHP security configuration in $$BACKEND_POD_NAME..."; \
		bin/kctl exec $$BACKEND_POD_NAME -- php -i | grep -E '^(expose_php|display_errors|display_startup_errors|log_errors|allow_url_fopen|allow_url_include|session.use_strict_mode|session.use_only_cookies|session.cookie_httponly|session.cookie_secure|memory_limit) =>'; \
	fi
# KUBECTL END

# HELM START
helm-prod-down:
	@ bin/helm uninstall $(RELEASE)
	@ bin/kctl delete secret $(RELEASE)-be-secrets --ignore-not-found
	@ bin/kctl delete secret $(RELEASE)-fe-secrets --ignore-not-found

helm-prod-up: create-be-env-secrets create-fe-env-secrets
	@ bin/helm install $(RELEASE) ./helm \
	-f ./helm/values-prod.yaml \
	--set backend.image.tag=$(VERSION) \
	--set frontend.image.tag=$(VERSION) \
	--set queue.image.tag=$(VERSION) \
	--set cron.image.tag=$(VERSION)

helm-local-down:
	@ bin/helm uninstall $(RELEASE)
	@ bin/kctl delete secret $(RELEASE)-be-secrets --ignore-not-found
	@ bin/kctl delete secret $(RELEASE)-fe-secrets --ignore-not-found

helm-local-up: create-be-env-secrets create-fe-env-secrets
	@ bin/helm install $(RELEASE) ./helm \
	-f ./helm/values-local.yaml \
	--set backend.image.tag=$(VERSION) \
	--set frontend.image.tag=$(VERSION) \
	--set queue.image.tag=$(VERSION) \
	--set cron.image.tag=$(VERSION)

helm-get-release:
	@ bin/helm list

# create-be-env-secrets create-fe-env-secrets should be put like that, so they run and finish before upgrade
helm-prod-upgrade: create-be-env-secrets create-fe-env-secrets
	@ bin/helm upgrade $(RELEASE) ./helm \
	-f ./helm/values-prod.yaml \
	--set backend.image.tag=$(VERSION) \
	--set frontend.image.tag=$(VERSION) \
	--set queue.image.tag=$(VERSION) \
	--set cron.image.tag=$(VERSION) \
	--atomic --wait --timeout 5m

# create-be-env-secrets create-fe-env-secrets should be put like that, so they run and finish before upgrade
helm-local-upgrade: create-be-env-secrets create-fe-env-secrets
	@ bin/helm upgrade $(RELEASE) ./helm \
	-f ./helm/values-local.yaml \
	--set backend.image.tag=$(VERSION) \
	--set frontend.image.tag=$(VERSION) \
	--set queue.image.tag=$(VERSION) \
	--set cron.image.tag=$(VERSION) \
	--atomic --wait --timeout 5m

# Restart workloads to reload environment variables from Kubernetes Secrets
helm-restart:
	@ bin/kctl rollout restart deployment $(RELEASE)-backend
	@ bin/kctl rollout restart deployment $(RELEASE)-frontend
	@ bin/kctl rollout restart deployment $(RELEASE)-queue
	@ bin/kctl rollout status deployment $(RELEASE)-backend --timeout=5m
	@ bin/kctl rollout status deployment $(RELEASE)-frontend --timeout=5m
	@ bin/kctl rollout status deployment $(RELEASE)-queue --timeout=5m

# you need to restore database from backups ./db-backups after rollback
# helm-rollback doesn't restore database!!!
helm-rollback:
	@ bin/helm rollback $(RELEASE)

helm-version:
	@echo $(VERSION)

helm-namespaces:
	@ bin/helm list -A

helm-history:
	@ bin/helm history $(RELEASE)

helm-lint:
	@ bin/helm lint ./helm

helm-debug:
	@ bin/helm template ./helm --debug

helm-debug-local:
	@ bin/helm template ./helm --debug -f ./helm/values-local.yaml

helm-debug-prod:
	@ bin/helm template ./helm --debug -f ./helm/values-prod.yaml
# HELM END
