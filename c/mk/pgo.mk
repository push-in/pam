# Profile-guided (PGO) and link-time (LTO) optimization of `pam`. Opt-in:
# without PGO/LTO nothing here applies.
#
#   PGO=generate PGO_PROFILE_DIR=dir   instrument the C core; profile goes to dir/core
#   PGO=use PGO_PROFILE_DIR=dir        optimize with dir/core
#   LTO=1                              link-time optimization (LTO_JOBS, default 6)
#
# These builds need their own BUILD=dir on the command line, so instrumented
# or LTO objects never mix with the default build/. Profiles are keyed by the
# object name relative to $(OBJ), so the generate and use builds may live in
# different directories.
#
# Whole recipe (PHP too, static SDK; P is any scratch profile directory):
#
#   PGO=generate PGO_PROFILE_DIR=$P OUT=$PWD/third_party/php-static-pgo-gen tools/build-static-php.sh
#   make STATIC_PHP=$PWD/third_party/php-static-pgo-gen PGO=generate PGO_PROFILE_DIR=$P BUILD=build-pgo-gen
#   tools/pgo-train.sh build-pgo-gen/bin/pam          # writes $P/php and $P/core
#   PGO=use LTO=1 PGO_PROFILE_DIR=$P OUT=$PWD/third_party/php-static-pgo tools/build-static-php.sh
#   make STATIC_PHP=$PWD/third_party/php-static-pgo PGO=use LTO=1 PGO_PROFILE_DIR=$P BUILD=build-pgo
#
# The PHP SDK records how it was built (static-php.mk): a PGO=generate SDK
# links libgcov, an LTO=1 SDK makes the link use -flto. With PGO=use and
# LTO=1 the link prints "does not start with profile prefix" warnings for
# its temporary files: harmless (the profile was read when compiling).

PGO ?=
LTO ?=
LTO_JOBS ?= 6

ifneq ($(PGO)$(filter 1,$(LTO)),)
ifneq ($(origin BUILD),command line)
$(error PGO/LTO builds need their own build directory: add BUILD=dir to the command line)
endif
endif

ifneq ($(PGO),)
ifeq ($(PGO_PROFILE_DIR),)
$(error PGO=$(PGO) needs PGO_PROFILE_DIR)
endif
PGO_CORE_PROFILE = $(abspath $(PGO_PROFILE_DIR))/core
ifeq ($(PGO),generate)
override CFLAGS += -fprofile-generate=$(PGO_CORE_PROFILE) -fprofile-prefix-path=$(abspath $(OBJ)) \
                   -fprofile-update=atomic
else ifeq ($(PGO),use)
override CFLAGS += -fprofile-use=$(PGO_CORE_PROFILE) -fprofile-prefix-path=$(abspath $(OBJ)) \
                   -fprofile-partial-training -fprofile-correction -Wno-missing-profile
else
$(error PGO must be generate or use)
endif
endif

ifeq ($(LTO),1)
override CFLAGS += -flto=$(LTO_JOBS)
endif
