#!/bin/bash

contact=contact.json
family=../../raw/content/family.json
jq=family.json.jq

redo-ifchange "$contact"
redo-ifchange "$family"
redo-ifchange "$jq"

cat "$family" | jq  \
	--slurpfile rawcontacts "$contact" \
	--from-file "$jq"
