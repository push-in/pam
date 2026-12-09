# Tooling commands answered in C without PHP (src/cli_native*.c), in the
# engine and in the small front binary of the static bundle. Their data
# tables come from the PHP sources (tools/cli-native-data.sh).
CLI_NATIVE_SOURCES := cli_native.c cli_native_project.c cli_native_cmds.c cli_native_plan.c
SOURCES += $(CLI_NATIVE_SOURCES)
FRONT_SOURCES += $(CLI_NATIVE_SOURCES)

CLI_NATIVE_DATA_SOURCES := cli/src/Catalog.php cli/src/Registry.php cli/src/Application.php cli/src/Project.php cli/src/Version.php cli/src/Artifacts.php \
                           cli/src/Ops/Manager/Ecosystem.php cli/src/Ops/Manager/Records.php

$(CLI_NATIVE_SOURCES:%.c=$(OBJ)/%.o) $(CLI_NATIVE_SOURCES:%.c=$(OBJ)/front/%.o): $(OBJ)/cli_native_data.h
$(CLI_NATIVE_SOURCES:%.c=$(OBJ)/%.o) $(CLI_NATIVE_SOURCES:%.c=$(OBJ)/front/%.o): override CFLAGS += -I$(OBJ)

$(OBJ)/cli_native_data.h: tools/cli-native-data.sh $(CLI_NATIVE_DATA_SOURCES) | $(OBJ)
	sh tools/cli-native-data.sh cli/src > $@.tmp
	mv $@.tmp $@
