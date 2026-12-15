- The macOS release archives no longer carry the PAM Native SDK checkout's
  `.git` directory in `share/pam/native` (about 25 MB of every v2.2.38 macOS
  archive, downloaded by each install and self-update). Both packaging
  scripts now fail when the packaged SDK holds a `.git` entry or a `build`
  or `build-*` directory (`scripts/check-native-tree.sh`).
