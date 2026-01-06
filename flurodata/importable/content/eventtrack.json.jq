include "fluro";

# Make all eventtracks, active and archived, available to the importer, as they are used to import attendance records.
# Some teams, like 63cdc905b099c400253e2ae4, have been genuinely deleted, so we ignore eventtracks with them as we can't
# import attendances to a nonexistent group.
map(select(includeRealms and excludeRealms)) |
map(select(.defaultExpectTeams[].status!="deleted"))
