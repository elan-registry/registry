# shellcheck shell=bash
# shellcheck disable=SC2034  # scripts/setup.sh reads these variables.
#
# Versions that scripts/setup.sh downloads. Sourced, not executed. Tests
# replace this file through SETUP_PINS_FILE.
#
# Each download URL names a commit, not a branch, so the content cannot change
# under the checksum. AUTOASSIGNUN_COMMIT fixes the git checkout. For the steps
# to move a pin, see scripts/README.md, "setup.sh", "Pins".

# mudmin/releases. The version is the one users/includes/user_spice_ver.php
# in the zip reports.
USERSPICE_VERSION='6.2.1'
USERSPICE_URL='https://raw.githubusercontent.com/mudmin/releases/a8b0e18c8a2fecba9733f7b93050060b1442dd50/latest.zip'
USERSPICE_SHA256='fb09ec62c98f0a1b53c2b9981a2ac99ffe2839d8b29ae8887aa30b118b6ed108'

# mudmin/usplugins. sendinblue must be 1.8.0 or later.
SENDINBLUE_URL='https://raw.githubusercontent.com/mudmin/usplugins/aad62a35f3f4b8e13ff7df81ea0110f58e886790/zip/sendinblue.zip'
SENDINBLUE_SHA256='05cb02c47aa989bc8021443adf6bbb112ddce9636aefd16b9caf351a4c008b4f'
GETSETTINGS_URL='https://raw.githubusercontent.com/mudmin/usplugins/aad62a35f3f4b8e13ff7df81ea0110f58e886790/zip/getsettings.zip'
GETSETTINGS_SHA256='a65ea3851d6d4ff8dd05f3b9a8a396f89cfb41d4f906a2a1ca9027a435e54102'

# Auto Assign Usernames. The commit ID fixes the content of a git checkout.
AUTOASSIGNUN_REPO='https://github.com/Brandin/userspice-auto-assign-username.git'
AUTOASSIGNUN_COMMIT='d7d5ec3002fffbaf4b4153c5e6f56a9f87b86815'
