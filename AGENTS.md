# AGENTS.md

This file provides guidance to coding agents when working with code in this repository.

## Blade Templates

AWF's Blade implementation (`src/Mvc/Compiler/Blade.php`) is a **custom, independent reimplementation** inspired by Laravel's Blade syntax — it is not a fork or port of Laravel's code. Assume no Laravel Blade feature works unless it is documented as implemented.

Before writing or editing any `.blade.php` template, read the `awf-blade` skill (`.claude/skills/awf-blade/SKILL.md`) for the full directive inventory, the AWF-specific directives, and the Laravel features AWF does not support.

## Code Conventions

- PHP 8.1 to 8.6 compatibility required (see `composer.json`)
- Deprecated features trigger `E_USER_DEPRECATED` errors (not exceptions)
- The framework bundles its own copy of Pimple in `src/Pimple/` (namespaced under `Awf\Pimple`)

## Tests

`composer test` (or `phing test`) runs the unit tests (`tests/unit/`), then the integration tests (`tests/integration/`, and
`tests/pgsql/` for those about PostgreSQL only) against throwaway database servers (`run-integration-tests.sh`).

Every run through these (one per database image) leaves one JSON
file per suite in `tests/integration/reports/`, which Git ignores: the commit, the versions, and each test's result. A raw
`phpunit` call records nothing. See "Test run records" in `../buildfiles/README.md`.

## Git: commit and tag outside the sandbox

Commits and tags are always signed, with a key held in 1Password. The 1Password signing agent is reached
over a local socket that agent sandboxes do not expose, so a sandboxed `git commit` or `git tag` **always**
fails (e.g. `error: 1Password: Could not connect to socket. Is the agent running?`).

Run every `git commit` and `git tag` **outside the sandbox from the first attempt** — in Claude Code with
`dangerouslyDisableSandbox: true`, in other harnesses with their equivalent unsandboxed / escalated
execution. Do not try the sandboxed form first, do not diagnose the failure, and never work around it
with `--no-gpg-sign`, `-c commit.gpgsign=false` or unsigned tags.

## Project memory

Project memory lives in `.claude/memory/`, committed with the code, so that it is shared across machines
and across agentic harnesses (Claude Code, Codex, Qwen Code, Kimi Code, Junie, …).

Read the relevant file **before** starting work that matches its trigger:

| Before you… | Read |
|---|---|
| add, change or translate language strings (`language/*.ini`), or any change touching `en-GB.ini` keys | `.claude/memory/translations.md` |

### Recording new memories

This is the **default and only** place for project memory. Do not write memories for this project to a
harness's private memory store (such as Claude Code's auto-memory under `~/.claude/projects/`); write
them here instead:

- Add to the existing topic file when one fits; otherwise create a new kebab-case `.md` file named after
  the topic, and add a row for it to the table above with a concrete trigger.
- Plain Markdown, no frontmatter. State the rule, then **Why:** (the reason or incident behind it) and
  **How to apply:**. Link related files with relative Markdown links.
- Don't record what the code, Git history or an existing `AGENTS.md` already says — update that
  `AGENTS.md` instead when the rule belongs there. Remove or correct entries that turn out wrong.
- These files are committed: no secrets, credentials, customer data or personal details.
