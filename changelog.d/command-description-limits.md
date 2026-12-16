- **Security:** a registered command's `description` (`pam.json` `commands`, a package's
  `extra.pam.commands`) can no longer write to the developer's terminal. `pam commands` printed
  it as it came, so an installed package could clear the screen, retitle the window and forge
  output with ANSI/OSC escapes (CWE-150). Discovery now refuses a description with a control
  character (C0, DEL, C1) or longer than the documented 240 characters (counted in characters,
  not bytes), with `PAM-E005` naming the command and `pam.json` or the package; the text
  listing prints any control character left as `?`.
