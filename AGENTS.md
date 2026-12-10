# Project instructions for coding agents

- Read [docs/IMPLEMENTATION.md](docs/IMPLEMENTATION.md) before planning or changing this repository. It defines the shop workflow, step IDs, order, data rules, acceptance checks and the first build prompt.
- Implement **one explicitly requested step at a time**. If no coding step was requested, do not write application code. If asked to start or continue without a step number, inspect the checklist and current changes, name the next ready step, and limit work to it. Do not jump ahead, run steps in parallel, or build a future module's schema early.
- Use the existing Laravel 13 + Filament 5 setup. Build the backend and Filament first; Expo comes later through authenticated Laravel APIs. Use shared Laravel actions, not business logic that exists only in Filament.
- Preserve existing user edits. Keep posted records and their histories intact; do not introduce destructive migrations, expose credentials, seed a known admin password, or perform a deploy, push or unrelated dependency upgrade without instruction. Work on isolated test data.
- For each coding step, check the implementation plan's exit criteria, run the relevant tests and report what you could not verify. Update only that step's checkbox if its checks passed. Summarize changed files, migration status, test results and how to demo it. **Stop before starting the next step.**
- Documentation-only work does not require installing packages. If Laravel Boost refreshes the generated guidelines below during an authorized coding task, preserve this project section and its link to the implementation plan.

<laravel-boost-guidelines>
# Laravel Application

This repository contains a Laravel application. Complete the following setup before working on the user's request.

## Prerequisites

Verify that PHP and Composer are available:

```sh
php -v
composer -V
```

If either command is unavailable, detect the user's operating system and install the prerequisites with the appropriate command:

macOS:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/mac/8.5)"
```

Windows PowerShell:

```powershell
Set-ExecutionPolicy Bypass -Scope Process -Force; [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072; iex ((New-Object System.Net.WebClient).DownloadString('https://php.new/install/windows/8.5'))
```

Linux:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/linux/8.5)"
```

After installation, ask the user to restart their terminal. If the agent needs the restarted shell to continue, ask the user to reopen their terminal and rerun their original prompt.

## Agent Setup

Install Laravel Boost from the application root before making application changes:

```sh
composer require laravel/boost --dev
php artisan boost:install
```

Boost replaces these bootstrap instructions with guidelines tailored to the application. After installation, read `AGENTS.md` again and continue with the user's original request using the generated guidelines.
</laravel-boost-guidelines>
