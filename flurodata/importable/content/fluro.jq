
# Filter to include objects in --includedRealms
def includeRealms:
	if $ARGS.named.includedRealms then .realms[].slug | IN($ARGS.named.includedRealms[]) else true end;

# Filter to exclude objects not in --excludedRealms
def excludeRealms:
	if $ARGS.named.excludedRealms then
		(
		.realms | 
			map(select(
						(._discriminator | not) and .slug!="realm-congregations"
			)) as $congregationRealms | 
			($congregationRealms|length)==1 and
		($congregationRealms[0].slug | IN($ARGS.named.excludedRealms[]))
		) | not 
	else 
		true
	end; 


def filter_families_of_contacts($contacts):
	($contacts | map(select(.family)) | map(.family._id)) as $familyids_of_contacts |
	(map(select( ._id as $familyid | $familyids_of_contacts | index($familyid))));

