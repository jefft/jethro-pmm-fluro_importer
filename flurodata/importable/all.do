#!/bin/bash
types=(team family persona attendance event eventtrack family contact team contactdetail article song roster)

# An array of $type.json
json=("${types[@]/#/content/}")
json=("${json[@]/%/.json}")
redo-ifchange "${json[@]}"

redo event-attendees.json
redo eventtrack-attendees.json
redo eventtrack-congregations.json

{
	printf "\e[1m%-20s %-30s %s\e[0m\n" "Data Type" "Original" "Importable"
	for t in "${types[@]}"; do
		printf "%-20s %-30s %s\n" "$t" "$(cat "../raw/content/$t.json" | jq length)" "$(cat content/"$t.json" | jq length)"
	done

	# Should be no difference
	printf "%-20s %-30s %s\n" "event-attendees" "$(cat "content/event.json" | jq length)" "$(cat "event-attendees.json" | jq length)"
	printf "%-20s %-30s %s\n" "eventtrack-congregations" "$(cat "content/eventtrack.json" | jq length)" "$(cat "eventtrack-congregations.json" | jq length)"
} >&2
