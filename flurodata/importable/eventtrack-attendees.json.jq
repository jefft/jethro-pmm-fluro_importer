# Given a series of events, this returns the 'team' (group) associated with the event (via eventtrack) and who attended
# that team's events. This is used by the importer for 'implied' group memberships

# We are fed event-attendees.json, which are 'event' objects augmented by an 'attendees' array.
# Sort and group by the event track
sort_by(.track._id) |
group_by(.track._id) | 
# Generate a unique set of attendee values for each event track
map({trackid: .[0].track._id, trackslug: .[0].track.slug, attendees: [.[].attendees] | flatten | unique}) |

# Ignore the null (one-off) events with no track
map(select(.trackid!=null)) |

$eventtracks[0] as $eventtrack |
# Look up the .trackid from eventtracks.json, and append a 'trackteam' with the defaultExpectTeams id
map(. + {trackteam: (. as $cur | $eventtracks[0] | map(select(._id==$cur.trackid))[].defaultExpectTeams[]._id) } )
