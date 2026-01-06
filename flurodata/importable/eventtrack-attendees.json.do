# Generate a list of implied team memberships, inferred from attendances of events. See eventtrack-attendees.json.jq
redo-ifchange event-attendees.json content/eventtrack.json
cat event-attendees.json | jq --slurpfile eventtracks content/eventtrack.json --from-file eventtrack-attendees.json.jq
