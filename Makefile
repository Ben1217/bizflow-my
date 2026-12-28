.PHONY: up seed test shell sandbox-up sandbox-seed sandbox-stop

SANDBOX = docker compose -f compose.yaml -f compose.sandbox.yaml

up:
	docker compose run --rm setup
	docker compose up -d --wait

seed:
	docker compose exec -T app php artisan migrate --seed

test:
	docker compose exec -T app php artisan test

shell:
	docker compose exec app bash

# LHDN's real sandbox, with a database of its own. See README.md.
sandbox-up:
	$(SANDBOX) up -d --wait

sandbox-seed:
	$(SANDBOX) exec -T app php artisan migrate --seed

sandbox-stop:
	$(SANDBOX) stop
