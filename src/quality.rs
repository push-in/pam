use std::ffi::{OsStr, OsString};
use std::path::{Component, Path, PathBuf};
use std::process::Command;

use crate::composer;
use crate::php::PhpRuntime;

pub fn format(
    executable: &OsStr,
    project: &Path,
    check: bool,
    paths: Vec<OsString>,
) -> Result<u8, String> {
    let Some((formatter, arguments)) = formatter_command(project, check, paths) else {
        return Err(
            "no supported formatter is installed; PAM recognizes pam-native-format, Laravel Pint, PHP-CS-Fixer, and PHPCBF"
                .to_owned(),
        );
    };
    run_php_tool(executable, project, &formatter, &arguments)
}

pub fn lint(executable: &OsStr, project: &Path) -> Result<u8, String> {
    let mut gates = 0_u8;
    if formatter_command(project, true, Vec::new()).is_some() {
        gates += 1;
        // `pam format` resolves the project's source directories itself.
        let status = run_pam_subcommand(
            executable,
            project,
            &[OsString::from("format"), OsString::from("--check")],
        )?;
        if status != 0 {
            return Ok(status);
        }
    }
    if project.join("composer.json").is_file() {
        gates += 1;
        let status = run_pam_subcommand(
            executable,
            project,
            &[
                OsString::from("composer"),
                OsString::from("validate"),
                OsString::from("--strict"),
                OsString::from("--no-interaction"),
            ],
        )?;
        if status != 0 {
            return Ok(status);
        }
    }
    let phpstan = project.join("vendor/bin/phpstan");
    if phpstan.is_file() {
        return run_php_tool(
            executable,
            project,
            &phpstan,
            &[
                OsString::from("analyse"),
                OsString::from("--no-progress"),
                OsString::from("--memory-limit=1G"),
            ],
        );
    }
    if gates == 0 {
        println!(
            "No optional formatter or static analyzer is installed; project contracts passed."
        );
    } else {
        println!(
            "Quality contracts passed. PHPStan is not installed; static analysis was skipped."
        );
    }
    Ok(0)
}

/// Source paths `pam format` and `pam lint` check when none are given:
/// `sources` in pam.json, else the existing PSR-4 directories of composer.json
/// (`autoload` and `autoload-dev`), else `src/` or `app/`. An empty result lets
/// the formatter apply its own default.
pub fn default_sources(project: &Path) -> Vec<OsString> {
    let read = |name: &str| -> Option<serde_json::Value> {
        serde_json::from_slice(&std::fs::read(project.join(name)).ok()?).ok()
    };
    let relative = |path: &str| -> Option<PathBuf> {
        let trimmed = path.trim_end_matches('/');
        let path = PathBuf::from(if trimmed.is_empty() { "." } else { trimmed });
        path.components()
            .all(|component| matches!(component, Component::Normal(_) | Component::CurDir))
            .then_some(path)
    };
    let mut sources: Vec<PathBuf> = Vec::new();
    let push = |path: PathBuf, sources: &mut Vec<PathBuf>| {
        if !sources.contains(&path) {
            sources.push(path);
        }
    };

    if let Some(declared) = read("pam.json")
        .as_ref()
        .and_then(|manifest| manifest.get("sources"))
        .and_then(serde_json::Value::as_array)
    {
        for path in declared.iter().filter_map(serde_json::Value::as_str) {
            if let Some(path) = relative(path) {
                push(path, &mut sources);
            }
        }
        if !sources.is_empty() {
            return sources.into_iter().map(PathBuf::into_os_string).collect();
        }
    }

    if let Some(manifest) = read("composer.json") {
        for section in ["autoload", "autoload-dev"] {
            let Some(mappings) = manifest
                .get(section)
                .and_then(|autoload| autoload.get("psr-4"))
                .and_then(serde_json::Value::as_object)
            else {
                continue;
            };
            for value in mappings.values() {
                let paths = match value {
                    serde_json::Value::String(path) => vec![path.as_str()],
                    serde_json::Value::Array(paths) => {
                        paths.iter().filter_map(serde_json::Value::as_str).collect()
                    }
                    _ => Vec::new(),
                };
                for path in paths.into_iter().filter_map(relative) {
                    if project.join(&path).is_dir() && !path.starts_with("vendor") {
                        push(path, &mut sources);
                    }
                }
            }
        }
    }

    if sources.is_empty()
        && let Some(fallback) = ["src", "app"]
            .into_iter()
            .find(|directory| project.join(directory).is_dir())
    {
        sources.push(PathBuf::from(fallback));
    }
    sources.into_iter().map(PathBuf::into_os_string).collect()
}

fn run_pam_subcommand(
    executable: &OsStr,
    project: &Path,
    arguments: &[OsString],
) -> Result<u8, String> {
    let status = Command::new(executable)
        .args(arguments)
        .current_dir(project)
        .status()
        .map_err(|error| format!("cannot run PAM quality gate: {error}"))?;

    Ok(status.code().unwrap_or(1).clamp(0, u8::MAX as i32) as u8)
}

pub fn outdated(executable: &OsStr, project: &Path, direct: bool) -> Result<u8, String> {
    in_project(project, || {
        let mut arguments = vec![OsString::from("outdated")];
        if direct {
            arguments.push(OsString::from("--direct"));
        }
        composer::run(executable, &arguments)
    })
}

fn formatter_command(
    project: &Path,
    check: bool,
    paths: Vec<OsString>,
) -> Option<(PathBuf, Vec<OsString>)> {
    let binary = |name: &str| project.join("vendor/bin").join(name);
    let native = binary("pam-native-format");
    if native.is_file() {
        let mut arguments = Vec::new();
        if check {
            arguments.push(OsString::from("--check"));
        }
        arguments.extend(if paths.is_empty() {
            vec![OsString::from("src")]
        } else {
            paths
        });
        return Some((native, arguments));
    }
    let pint = binary("pint");
    if pint.is_file() {
        let mut arguments = Vec::new();
        if check {
            arguments.push(OsString::from("--test"));
        }
        arguments.extend(paths);
        return Some((pint, arguments));
    }
    let fixer = binary("php-cs-fixer");
    if fixer.is_file() {
        let mut arguments = vec![OsString::from("fix")];
        if check {
            arguments.extend([OsString::from("--dry-run"), OsString::from("--diff")]);
        }
        arguments.extend(if paths.is_empty() {
            vec![OsString::from(".")]
        } else {
            paths
        });
        return Some((fixer, arguments));
    }
    let phpcbf = binary(if check { "phpcs" } else { "phpcbf" });
    if phpcbf.is_file() {
        return Some((
            phpcbf,
            if paths.is_empty() {
                vec![OsString::from(".")]
            } else {
                paths
            },
        ));
    }
    None
}

fn run_php_tool(
    executable: &OsStr,
    project: &Path,
    tool: &Path,
    arguments: &[OsString],
) -> Result<u8, String> {
    in_project(project, || {
        // Composer bin proxies and PHAR tools own their bootstrap. Preloading the
        // application's autoloader can collide with scoped dependencies (PHPStan
        // is a common example), so tooling runs in an isolated Embed lifecycle.
        let mut runtime = PhpRuntime::initialize_tool(executable, tool, arguments)?;
        runtime.execute_file(tool)
    })
}

fn in_project<T>(
    project: &Path,
    operation: impl FnOnce() -> Result<T, String>,
) -> Result<T, String> {
    let original = std::env::current_dir().map_err(|error| error.to_string())?;
    std::env::set_current_dir(project)
        .map_err(|error| format!("cannot enter {}: {error}", project.display()))?;
    let result = operation();
    std::env::set_current_dir(&original)
        .map_err(|error| format!("cannot restore {}: {error}", original.display()))?;
    result
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::fs;
    #[cfg(unix)]
    use std::os::unix::fs::PermissionsExt;

    fn temporary(name: &str) -> PathBuf {
        std::env::temp_dir().join(format!("pam-quality-{name}-{}", std::process::id()))
    }

    #[test]
    fn selects_contextual_formatters_and_check_flags() {
        let root = temporary("formatters");
        fs::create_dir_all(root.join("vendor/bin")).unwrap();
        fs::write(root.join("vendor/bin/pint"), "<?php\n").unwrap();
        let (tool, arguments) = formatter_command(&root, true, Vec::new()).unwrap();
        assert_eq!(tool, root.join("vendor/bin/pint"));
        assert_eq!(arguments, vec![OsString::from("--test")]);

        fs::write(root.join("vendor/bin/pam-native-format"), "<?php\n").unwrap();
        let (tool, arguments) = formatter_command(&root, false, Vec::new()).unwrap();
        assert_eq!(tool, root.join("vendor/bin/pam-native-format"));
        assert_eq!(arguments, vec![OsString::from("src")]);
        fs::remove_dir_all(root).unwrap();
    }

    #[test]
    fn default_sources_follow_the_project_layout() {
        let root = temporary("sources");
        fs::create_dir_all(root.join("app")).unwrap();
        fs::create_dir_all(root.join("database/seeders")).unwrap();
        fs::create_dir_all(root.join("tests")).unwrap();
        assert_eq!(default_sources(&root), vec![OsString::from("app")]);

        fs::write(
            root.join("composer.json"),
            r#"{"autoload":{"psr-4":{"App\\":"app/","Database\\Seeders\\":["database/seeders/","missing/"],"Escape\\":"../outside/"}},"autoload-dev":{"psr-4":{"Tests\\":"tests/","App\\":"app"}}}"#,
        )
        .unwrap();
        assert_eq!(
            default_sources(&root),
            ["app", "database/seeders", "tests"].map(OsString::from)
        );

        fs::write(
            root.join("pam.json"),
            r#"{"schema":1,"type":1,"name":"Sources","sources":["app/","routes.php","/etc"]}"#,
        )
        .unwrap();
        assert_eq!(
            default_sources(&root),
            ["app", "routes.php"].map(OsString::from)
        );

        fs::remove_dir_all(&root).unwrap();
        fs::create_dir_all(root.join("src")).unwrap();
        fs::create_dir_all(root.join("app")).unwrap();
        assert_eq!(default_sources(&root), vec![OsString::from("src")]);
        fs::remove_dir_all(root).unwrap();
    }

    #[cfg(unix)]
    #[test]
    fn lint_isolates_formatter_and_composer_lifecycles_in_child_processes() {
        let root = temporary("lint-isolation");
        fs::create_dir_all(root.join("vendor/bin")).unwrap();
        fs::write(root.join("vendor/bin/pam-native-format"), "<?php\n").unwrap();
        fs::write(root.join("composer.json"), "{}").unwrap();
        let executable = root.join("pam-test");
        fs::write(
            &executable,
            "#!/bin/sh\nprintf '%s\\n' \"$*\" >> lint-calls.txt\n",
        )
        .unwrap();
        fs::set_permissions(&executable, fs::Permissions::from_mode(0o700)).unwrap();

        assert_eq!(lint(executable.as_os_str(), &root).unwrap(), 0);
        assert_eq!(
            fs::read_to_string(root.join("lint-calls.txt")).unwrap(),
            "format --check\ncomposer validate --strict --no-interaction\n",
        );
        fs::remove_dir_all(root).unwrap();
    }
}
