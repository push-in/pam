- `pam init --template native` writes `"$schema": "vendor/pushinbr/pam-native/packages/native/resources/pam-native.schema.json"`
  in `pam-native.json`, where `pushinbr/pam-native` ships the schema. The path it wrote,
  `vendor/pushinbr/pam-native/resources/...`, never existed, so editors found no schema for
  completion and validation of the manifest. Existing projects can change the line by hand.
