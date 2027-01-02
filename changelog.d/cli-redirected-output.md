- `pam lint`, `pam format` and the other commands that run tools one after another no longer
  lose output when it is redirected to a file (`pam lint > lint.log 2>&1`): each tool wrote from
  the start of the file, over the lines of the gates before it.
