#!/bin/bash
redo-ifchange "$1.jq"
cat "../../raw/content/$2" |\
	jq \
	--argjson excludedRealms '["realm-st-oswald-s-haberfield"]' \
	--from-file "$1.jq"
