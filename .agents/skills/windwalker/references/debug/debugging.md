# Lyra CLI Debugging

## Start with the CLI surface

- Run `php lyra list` and `php lyra help <command>` to confirm the command contract.
- Re-run with `-v`, `-vv`, or `-vvv` when the command supports verbose diagnostics.
- Use `--no-interaction` to reproduce automation and missing-input failures.
- Check the command's exit status; a successful-looking message is not a substitute for status `0`.

## Trace the implementation

1. Locate the command in `src/Command/` and its registration in `etc/commands.php`.
2. Follow injected services through `src/Provider/AppProvider.php` and `src/Services/`.
3. For external processes, inspect `src/Process/` and capture stderr separately from stdout.
4. For HTTP behavior, use the existing client factory or a test mock; never debug with a real token in output.
5. For file writes, reproduce in an isolated temporary directory and inspect the resulting paths.

This repository does not have Windwalker web routes, compiled application configuration, database
connections or web profiler history. Do not use host-app debugging commands such as `debug:routes`,
`debug:config`, database queries or browser session tools for a CLI-only issue.
