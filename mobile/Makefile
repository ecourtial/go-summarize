.PHONY: help install run run-ios test linter audit

## —— 🎶 The go-summarize mobile Makefile 🎶 ——————————————————————————————————————————
help: ## Outputs this help screen.
	@grep -E '(^[a-zA-Z0-9_-]+:.*?##.*$$)|(^##)' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}{printf "\033[32m%-30s\033[0m %s\n", $$1, $$2}' | sed -e 's/\[32m##/[33m/'

## —— Environment 🚀 —————————————————————————————————————————————————————————————————
install: ## Install dependencies and the NativePHP native project (run once)
	composer install \
	&& php artisan native:install

run: ## Launch the app (e.g. on a simulator) with hot reload
	php artisan native:run --watch

run-ios: ## Build and deploy the app on an iOS device
	php artisan native:run ios

## —— Tests ✅✨ —————————————————————————————————————————————————————————————————
test: ## Run the PHPUnit tests
	composer test

## —— Coding standards/lints/tools ✨ ————————————————————————————————————————————————
linter: ## Run Laravel Pint in fix mode
	vendor/bin/pint

audit: ## Launch composer audit
	composer audit
