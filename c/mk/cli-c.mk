# Part C (ship/distribution commands): build-time data the PHP CLI reads from
# the install layout.
#
#   share/pam/update-authority.json  the self-update signing identities, taken
#       from PAM_UPDATE_SIGNING_IDENTITY_SHA256 and
#       PAM_UPDATE_NEXT_SIGNING_IDENTITY_SHA256 when the release is built (as
#       Rust's option_env!); without them self-update refuses to run.
#   share/pam/install.sh  the verified installer that `pam self-update` runs.
#
# The first rule here only adds prerequisites to `all`, so the default goal
# stays `all`.

all: $(BUILD)/share/pam/update-authority.json $(BUILD)/share/pam/install.sh

$(BUILD)/share/pam/update-authority.json: pamc-cli-c-force
	@mkdir -p $(@D)
	@sh tools/update-authority.sh "$@" "$(PAM_UPDATE_SIGNING_IDENTITY_SHA256)" "$(PAM_UPDATE_NEXT_SIGNING_IDENTITY_SHA256)"

$(BUILD)/share/pam/install.sh: ../install.sh
	@mkdir -p $(@D)
	cp ../install.sh $@

.PHONY: pamc-cli-c-force
pamc-cli-c-force:
