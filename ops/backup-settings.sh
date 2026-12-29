#!/bin/sh

# Read a named value without interpreting the release's dotenv file as shell code.
backup_read_setting() {
  sed -n "s/^$1=//p" "$CURRENT/.env" | tail -n 1 | tr -d '\r'
}
