######
# Return only families we wish to import, i.e. ones depended on by contacts we wish to import.
# This includes families in excluded realms if necessary
######

include "fluro";
$rawcontacts[0] as $contacts |
filter_families_of_contacts($contacts)
