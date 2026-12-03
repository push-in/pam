# HTTP/3 (QUIC): ngtcp2 + nghttp3, vendored in third_party/ (MIT), compiled
# with the core's flags (PGO/LTO included) and linked into `pam`. The QUIC TLS
# backend is ngtcp2_crypto_ossl, which needs OpenSSL >= 3.5 (SSL_set_quic_tls_cbs).
#
# Built when the OpenSSL headers are 3.5 or newer: the static and PGO builds
# (STATIC_PHP SDK, OpenSSL 3.5 LTS) or H3_OPENSSL=dir (include/ and lib/ of an
# OpenSSL 3.5 whose libssl the shared build links). The shared build on the
# Rust-era bundle (OpenSSL 3.0.2) has no QUIC API: it serves HTTP/1.1 and
# HTTP/2 only, and advertises no Alt-Svc. H3=0 turns the module off.
H3 ?= 1
H3_SSL_INCLUDE := $(if $(H3_OPENSSL),$(H3_OPENSSL)/include,$(if $(STATIC_PHP),$(STATIC_PHP)/include))
H3_SSL_VERSION := $(if $(H3_SSL_INCLUDE),$(shell sed -n 's/^\# *define OPENSSL_VERSION_MINOR *\([0-9]*\).*/\1/p' $(H3_SSL_INCLUDE)/openssl/opensslv.h 2>/dev/null))

ifeq ($(H3)$(if $(filter-out 0 1 2 3 4,$(H3_SSL_VERSION)),ok),1ok)
SOURCES += h3.c
H3_CFLAGS := -I$(CURDIR)/third_party/ngtcp2/lib/includes -I$(CURDIR)/third_party/ngtcp2/crypto/includes \
             -I$(CURDIR)/third_party/nghttp3/lib/includes -I$(H3_SSL_INCLUDE) \
             -DNGTCP2_STATICLIB -DNGHTTP3_STATICLIB
H3_LIB_FLAGS := $(H3_CFLAGS) -I$(CURDIR)/third_party/ngtcp2/lib -I$(CURDIR)/third_party/ngtcp2/crypto \
                -I$(CURDIR)/third_party/nghttp3/lib -DHAVE_ARPA_INET_H=1 -DHAVE_NETINET_IN_H=1 -DHAVE_NETINET_IP_H=1 \
                -DHAVE_UNISTD_H=1 -DHAVE_ENDIAN_H=1 -DHAVE_BYTESWAP_H=1 -DHAVE_DECL_BE64TOH=1 -DHAVE_DECL_BSWAP_64=1
H3_LIB_SOURCES := $(wildcard third_party/ngtcp2/lib/*.c) third_party/ngtcp2/crypto/shared.c \
                  third_party/ngtcp2/crypto/ossl/ossl.c $(wildcard third_party/nghttp3/lib/*.c) \
                  third_party/nghttp3/lib/sfparse/sfparse.c
H3_OBJECTS := $(patsubst third_party/%.c,$(OBJ)/h3/%.o,$(H3_LIB_SOURCES))

$(OBJ)/h3.o: override CFLAGS += $(H3_CFLAGS)
$(OBJ)/h3/%.o: third_party/%.c
	@mkdir -p $(dir $@)
	$(CC) $(CFLAGS) $(H3_LIB_FLAGS) -w -c $< -o $@

# the binary with PHP: bin/pam, or libexec/pam-engine in the static bundle
$(BUILD)/bin/pam $(BUILD)/libexec/pam-engine: $(H3_OBJECTS)
EXTRA_LIBS += $(H3_OBJECTS)
ifdef H3_OPENSSL
EXTRA_LIBS += -L$(H3_OPENSSL)/lib
endif
endif
