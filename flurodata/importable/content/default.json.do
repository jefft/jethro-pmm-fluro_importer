#!/bin/bash

json="../../raw/content/$2.json"
redo-ifchange "$json"
cat "$json" |\
	jq \
	--argjson excludedRealms '["realm-st-oswald-s-haberfield"]' \
	--from-file default_includes_excludes.jq
