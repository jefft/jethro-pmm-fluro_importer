include "fluro";

# Events are either service meetings or group meetings. We import attendance_records from them.
# Import any event in a non-deleted service or small group event track in the last year.
map(select(includeRealms and excludeRealms)) |
# Events don't need to have a track (i.e. be repeating). E.g. "2022 Summer Basecamp Kids" is an event with a group, and
# attendees that we want to import. But if there is a track, it mustn't be deleted
map(select((.track? | .status) != "deleted")) |
map(select( ((.expectTeams // []) | any(.status != "deleted") )))
