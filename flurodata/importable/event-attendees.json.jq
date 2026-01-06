# Note that this processes content/event.json with St Oswald's already omitted. $guests[0] is the contents of ../raw/event-guestlists.json
# Don't require events to be in a 'track'. We want one-offs like 'Winter Basecamp 2023'.
# map(select(has("track"))) |
map( {_id, status, title, _type, definition, startDate, track, headcount, stats} + {attendees: $guests[0][._id]})
