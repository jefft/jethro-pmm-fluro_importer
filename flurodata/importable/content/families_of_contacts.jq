# Filter to include objects in --includedRealms
def includeRealms:
	if $ARGS.named.includedRealms then .realms[].slug | IN($ARGS.named.includedRealms[]) else true end;

# Filter to exclude objects not in --excludedRealms
def excludeRealms:
	if $ARGS.named.excludedRealms then ( (.realms|length)==1 and (.realms[0].slug | IN($ARGS.named.excludedRealms[])) ) | not else true end; 

def filter_families_of_contacts($contacts):
	($contacts | map(select(.family)) | map(.family._id)) as $familyids_of_contacts |
	(map(select( ._id as $familyid | $familyids_of_contacts | index($familyid))));

$rawcontacts[0] | map(select(includeRealms and excludeRealms))	as $contacts |
$rawfamilies[0] | filter_families_of_contacts($contacts)		as $families_of_contacts |
$families_of_contacts
