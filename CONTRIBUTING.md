# Contributing to tca-api

Thank you for considering contributing to tca-api! We welcome contributions of all kinds.

## Local Development Setup

This extension uses DDEV for local development.

### 1. Start the Environment

```bash
ddev start
```

### 2. Install Dependencies

```bash
ddev composer install
```

### 3. Set up TYPO3 + fixtures

```bash
ddev init-typo3
```

## Running Tests

Tests use the TYPO3 Testing Framework and PHPUnit. You can run all tests or specific suites/files.

```bash
# Run all test suites
ddev exec vendor/bin/phpunit -c phpunit.xml

# Run a specific suite
ddev exec vendor/bin/phpunit -c phpunit.xml --testsuite Collection
ddev exec vendor/bin/phpunit -c phpunit.xml --testsuite Security
ddev exec vendor/bin/phpunit -c phpunit.xml --testsuite Write
ddev exec vendor/bin/phpunit -c phpunit.xml --testsuite Embed
ddev exec vendor/bin/phpunit -c phpunit.xml --testsuite Serialization
ddev exec vendor/bin/phpunit -c phpunit.xml --testsuite SiteSettings

# Run a single test file
ddev exec vendor/bin/phpunit -c phpunit.xml --filter PaginationTest
```

## Code Quality Standards

Please run all checks before submitting a pull request.

### Run All Checks

```bash
ddev composer sca
```

### Individual Tools

```bash
# PHP CS Fixer - fix code style
ddev composer php:fixer

# PHPStan - static analysis
ddev composer php:stan

# PHP syntax check
ddev composer php:lint

# TypoScript lint
ddev composer typoscript:lint

# YAML lint
ddev composer yaml:lint

# EditorConfig lint
ddev composer editorconfig:lint

# Translation validator
ddev composer language:lint

# Normalize composer.json
ddev composer composer:normalize
```

## Integration Branch

`integration` is a throwaway branch for testing several pull requests together. A workflow rebuilds it from `main` plus every open PR against `main` labelled `integration` whenever `main`, a labelled PR or a label changes, then runs the tests on it. PRs that conflict are skipped and listed in the job summary. PRs from forks are never merged, so their code never runs with a write token.

The branch is force-pushed on every rebuild: never base work on it, never open a PR against it, never merge it.

- Add a PR: add the `integration` label. Remove it: remove the label or close the PR.
- Rebuild by hand: run the "Integration branch" workflow, or [the rebuild script](https://github.com/maikschneider/reusable-workflows#integration-branch) locally (needs `gh`; leaves a detached HEAD, pushes only with `--push`):
  `curl -fsSL https://raw.githubusercontent.com/maikschneider/reusable-workflows/main/scripts/integration-branch.sh | bash`
- Test it in a project: `composer require maikschneider/tca-api:dev-integration`, or `git fetch origin integration && git checkout FETCH_HEAD` here.

## Getting Help

- **Issues:** Open an issue on GitHub for bugs or feature requests
- **Discussions:** Start a discussion for questions or ideas

## Code of Conduct

Please be respectful and constructive in all interactions.

## License

By contributing, you agree that your contributions will be licensed under GPL-2.0-or-later.

---

Thank you for contributing!
