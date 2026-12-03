# `pam start --admin-address` (control plane) and `--ingress-address` with
# `--pool` (pool ingress): src/control.h. SHA-256 of the admin token comes
# from libcrypto, already linked by tls.mk.
SOURCES += control_render.c control_plane.c control_worker.c ingress.c pools.c

# `make control-test`: unit tests ported from src/control_plane.rs.
$(BUILD)/bin/control-test: tests/control_plane_test.c src/control_render.c src/control.h
	mkdir -p $(BUILD)/bin
	$(CC) $(CFLAGS) $(WARN) -Isrc $(filter %.c,$^) -o $@ -Wl,-rpath,$(PHP_DIST)/lib -L$(PHP_DIST)/lib -l:libcrypto.so.3
control-test: $(BUILD)/bin/control-test
	$(BUILD)/bin/control-test
.PHONY: control-test
