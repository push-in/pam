# HTTP/3 (QUIC): ngtcp2 + nghttp3, vendored in third_party/ (MIT), compiled
# with the core's flags (PGO/LTO included) and linked into `pam`. The QUIC TLS
# backend is ngtcp2_crypto_ossl, which needs OpenSSL >= 3.5 (SSL_set_quic_tls_cbs).
#
# Every build has it, each with an OpenSSL 3.5:
#   static/PGO  the STATIC_PHP SDK's OpenSSL (linked by c/mk/static.mk)
#   macOS       the PHP SDK's static OpenSSL ($(PHP_DIST)/openssl, c/mk/darwin.inc)
#   shared      the bundle's libssl.so.3 is OpenSSL 3.0 (no QUIC API), so pam's C
#               code (TLS, HTTP/3, WebSocket, edge, data) links a private static
#               OpenSSL 3.5 from H3_OPENSSL (default third_party/openssl-quic,
#               built on first use by tools/build-openssl-quic.sh); its symbols
#               stay hidden, so PHP's openssl extension keeps the bundle's libssl.
# H3=0 turns the module off (no QUIC, no Alt-Svc).
H3 ?= 1
H3_DARWIN := $(filter Darwin,$(shell uname -s))
ifneq ($(H3_DARWIN),)
H3_OPENSSL ?= $(PHP_DIST)/openssl
else ifeq ($(STATIC_PHP),)
H3_OPENSSL ?= $(CURDIR)/third_party/openssl-quic
H3_PRIVATE_SSL := 1
endif
H3_SSL_INCLUDE := $(if $(H3_OPENSSL),$(H3_OPENSSL)/include,$(if $(STATIC_PHP),$(STATIC_PHP)/include))
# the private OpenSSL is built by this makefile: it is 3.5 by construction
H3_SSL_VERSION := $(if $(H3_PRIVATE_SSL),5,$(if $(H3_SSL_INCLUDE),$(shell sed -n 's/^\# *define OPENSSL_VERSION_MINOR *\([0-9]*\).*/\1/p' $(H3_SSL_INCLUDE)/openssl/opensslv.h 2>/dev/null)))

ifeq ($(H3)$(if $(filter-out 0 1 2 3 4,$(H3_SSL_VERSION)),ok),1ok)
SOURCES += h3.c
H3_CFLAGS := -I$(CURDIR)/third_party/ngtcp2/lib/includes -I$(CURDIR)/third_party/ngtcp2/crypto/includes \
             -I$(CURDIR)/third_party/nghttp3/lib/includes -I$(H3_SSL_INCLUDE) \
             -DNGTCP2_STATICLIB -DNGHTTP3_STATICLIB
H3_LIB_FLAGS := $(H3_CFLAGS) -I$(CURDIR)/third_party/ngtcp2/lib -I$(CURDIR)/third_party/ngtcp2/crypto \
                -I$(CURDIR)/third_party/nghttp3/lib -DHAVE_ARPA_INET_H=1 -DHAVE_NETINET_IN_H=1 -DHAVE_NETINET_IP_H=1 \
                -DHAVE_UNISTD_H=1 $(if $(H3_DARWIN),-DHAVE_DECL_BE64TOH=0 -DHAVE_DECL_BSWAP_64=0, \
                -DHAVE_ENDIAN_H=1 -DHAVE_BYTESWAP_H=1 -DHAVE_DECL_BE64TOH=1 -DHAVE_DECL_BSWAP_64=1)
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
ifdef H3_PRIVATE_SSL
# pam's C code compiles and links against the private OpenSSL 3.5: its objects
# and archives come before -lphp and the bundle's -l:libssl.so.3, and
# --exclude-libs keeps those symbols out of pam's dynamic table
H3_SSL_ARCHIVES := $(H3_OPENSSL)/lib/libssl.a $(H3_OPENSSL)/lib/libcrypto.a
override CFLAGS += -I$(H3_OPENSSL)/include
$(OBJ) $(H3_OBJECTS): | $(H3_OPENSSL)/lib/libssl.a
$(H3_SSL_ARCHIVES):
	tools/build-openssl-quic.sh $(H3_OPENSSL)
$(BUILD)/bin/pam: LDFLAGS += $(H3_OBJECTS) $(H3_SSL_ARCHIVES) -Wl,--exclude-libs,libssl.a:libcrypto.a
else
EXTRA_LIBS += $(H3_OBJECTS)
ifdef H3_OPENSSL
EXTRA_LIBS += -L$(H3_OPENSSL)/lib
endif
endif
endif
