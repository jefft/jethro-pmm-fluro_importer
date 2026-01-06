# Find the event tracks (repeating events) that map to Jethro congregations.
# I.e. event tracks matching: definition: autoCreateEvents is not null && serviceTime && expectedGroup is not null &&
# realms != St Oswald':
# https://app.fluro.io/events/tracks?filter=%7B%22operator%22%3A%22and%22,%22filters%22%3A%5B%7B%22operator%22%3A%22and%22,%22filters%22%3A%5B%7B%22guid%22%3A%2219a96ed5-d730-4000-8486-5db7907f0000%22,%22comparator%22%3A%22notempty%22,%22title%22%3A%22Auto%20Create%20Events%22,%22key%22%3A%22autoRecur%22,%22value%22%3Anull,%22value2%22%3Anull,%22values%22%3A%5B%5D,%22dataType%22%3A%22boolean%22%7D,%7B%22guid%22%3A%2219a96edd-4434-4000-8f15-8e808e3e2000%22,%22comparator%22%3A%22in%22,%22title%22%3A%22Definition%22,%22key%22%3A%22definition%22,%22value%22%3Anull,%22value2%22%3Anull,%22values%22%3A%5B%22serviceTime%22%5D%7D,%7B%22guid%22%3A%2219a96ee2-922b-4000-804b-2cec1b560800%22,%22comparator%22%3A%22notempty%22,%22title%22%3A%22Expect%20Group%2FTeam%20members%22,%22key%22%3A%22defaultExpectTeams%22,%22value%22%3Anull,%22value2%22%3Anull,%22values%22%3A%5B%5D,%22dataType%22%3A%22reference%22%7D,%7B%22guid%22%3A%2219ad46f0-566e-4000-84bf-daf35213f800%22,%22comparator%22%3A%22%21%3D%22,%22title%22%3A%22Realms%22,%22key%22%3A%22realms%22,%22value%22%3A%2260dd1bef254546466a2eab5a%22,%22value2%22%3Anull,%22values%22%3A%5B%5D,%22dataType%22%3A%22reference%22%7D%5D,%22guid%22%3A%2219ad46ed-3f82-4000-856f-b6aa41ca4800%22%7D%5D%7D

# Note that our input is content/eventtrack.json which has already filtered out St Oswald's
map(select(
	.status!="archived"
	and .definition == "serviceTime"

	# Filter out any other event tracks that aren't congregations
	and .title != "ASH Special Services"
	and .title != "FD 10 Preaching"
))
