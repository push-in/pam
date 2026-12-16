- **Security:** an atomic `Pam\Filesystem\File::write()` (the default) keeps the permission bits of
  the file it replaces. The temporary file it renames into place was created with `0666` minus the
  umask, so rewriting a `0600` secret left it `0644`, readable by every local user (CWE-732), while
  the blocking fallback (`file_put_contents()`) kept `0600`. The temporary file now gets the old
  bits before the first byte is written; setuid, setgid and sticky are dropped and the owner is the
  writer, as before. A new file still gets `0666` minus the umask.
