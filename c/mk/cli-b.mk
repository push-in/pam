# pam_cli native helpers for the PHP CLI commands (inotify watcher, process spawn).
SOURCES += watch.c spawn.c
$(OBJ)/watch.o $(OBJ)/spawn.o: override CFLAGS += $(PHP_CFLAGS)
