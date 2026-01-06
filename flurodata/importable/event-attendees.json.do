#!/bin/bash -eu
redo-ifchange ../raw/event-guestlists.json content/event.json

cat content/event.json | jq --slurpfile guests ../raw/event-guestlists.json --from-file event-attendees.json.jq
