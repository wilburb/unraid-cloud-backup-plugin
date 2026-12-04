#!/bin/bash
# Generate a small fake /mnt/user tree for scanner tests.
# Usage: make-tree.sh <target-dir>
set -euo pipefail

TARGET="${1:-}"
if [[ -z "$TARGET" ]]; then
  echo "usage: $0 <target-dir>" >&2
  exit 2
fi

mkfile() { # path size-bytes age-days
  mkdir -p "$(dirname "$1")"
  head -c "$2" /dev/zero > "$1"
  touch -d "$3 days ago" "$1"
}

# photos: stable, mostly small files
for i in 1 2 3 4 5; do mkfile "$TARGET/photos/2019/img$i.jpg" 2048 400; done
mkfile "$TARGET/photos/2024/big.raw" 2097152 200
mkfile "$TARGET/photos/2024/new.jpg" 4096 3

# share name with a space
mkfile "$TARGET/home videos/clip one.mp4" 3145728 500

# high churn
mkfile "$TARGET/ha-backups/a.tar" 1048576 2
mkfile "$TARGET/ha-backups/b.tar" 1048576 9
mkfile "$TARGET/ha-backups/c.tar" 1048576 40

# empty share
mkdir -p "$TARGET/empty"

# excluded by default
mkfile "$TARGET/appdata/app/config.db" 8192 1
mkfile "$TARGET/system/docker.img" 8192 1
