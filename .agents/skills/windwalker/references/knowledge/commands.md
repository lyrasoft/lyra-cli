# Lyra CLI Commands

## Entry points

- Development checkout: `php lyra <command>`
- Installed Composer binary: `lyra <command>`
- List commands: `php lyra list`
- Show command help: `php lyra help <command>`
- Show version: `php lyra --version`
- Disable prompts: `php lyra --no-interaction <command>`
- Increase diagnostics: `-v`, `-vv`, or `-vvv`

## Repository commands

The custom commands are registered in `etc/commands.php`:

- `agents:install` - install instructions and skills from GitHub
- `autocomplete` - create shell completion
- `pr` - fetch a pull request branch
- `ssh-key` - manage SSH key helpers
- `github:add-ssh`, `github:deploy-key`, `github:token` - GitHub operations
- `pstorm:pull-config`, `pstorm:push-config`, `pstorm:cs-fixer` - PhpStorm configuration helpers
- `pstorm:sniffer` - hidden legacy command that prints a deprecation notice without changing project settings

Symfony Console also exposes `list`, `help`, `completion` and other built-in commands.
Always use `php lyra list` in the current checkout instead of copying a command list into documentation.

## Adding a command

1. Add the class under `src/Command/` and implement the existing `Windwalker\Console\CommandInterface`.
2. Add `#[CommandWrapper(description: '...')]` and configure arguments/options in `configure()`.
3. Register the command name and class in `etc/commands.php`.
4. Verify `php lyra list`, `php lyra help <command>`, interactive behavior and `--no-interaction`.
