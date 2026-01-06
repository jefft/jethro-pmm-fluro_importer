#!/bin/bash
# Find the event tracks (repeating events) that map to Jethro congregations.
# See description in ./eventtrack-congregations.json.jq
set -x
redo-ifchange "content/eventtrack.json"
cat "content/eventtrack.json" |\
	jq \
	--from-file "eventtrack-congregations.json.jq"
