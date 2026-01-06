# Overall Purpose

I have a web application for a church management system called Jethro, written in PHP, using MySQL. Our task is to create a 'Fluro importer', which will import data into Jethro from another system called Fluro.

Please create the importer in modern PHP, in file ./fluroimporter.php.

The importer should be a CLI app, with declare(strict_types=1). The importer should make use of the existing Jethro API to create Jethro data structures. Please read the Jethro source in ../ to see how to do this. The ../scripts/ directory contains other CLI apps that may be useful to emulate. You may inspect oldimporter.php, a past attempt at creating this importer that was not good enough. 

It is also possible to connect directly to the underlying MySQL database with mysql. Do this at any time to
infer the database schema. Although using APIs is preferable, it is okay to read and write to the database directly on
tables that do not have a 'history' column.


# Fluro data

The Fluro data to be imported is in JSON format in fluroimporter/flurodata/importable/content/*.json. Please ignore fluroimporter/flurodata/importable/content/*.id.json and fluroimporter/flurodata/importable/content/*.list.json. Please do not read fluroimporter/flurodata/importable/content/*.json files directly as they are rather large - rather, get the first 5 records with 'jq .[:5]'.

You will notice '_type' JSON attributes - these types are (usually) defined in fluroimporter/flurodata/importable/defined/$type.json, which you may read in full to get a fuller understanding of the data.

# Importer design

The importer should be written in a particular order, reflecting the order of data dependencies. The steps are listed
below with '## ' (markdown heading 2) prefix.

# FluroData class and subclasses

First, in fluroobjects.php, please create a FluroData abstract class, that will abstract the details of how Fluro JSON data is obtained.

FluroData should have an enum 'FluroDefinition' with values: contact, contactdetail, roster, team, definition, family, interaction, event, eventtrack, song

It should have methods:

```php
// Get parsed JSON representation of a data type in Fluro ('defined/type/$definitionName' endpoint), where $definitionName is a type like 'contact', 'contactdetail'
function getTypeDefinition(FluroDefinition $definition) :  string;

// Get parsed JSON representation of all Fluro data of type $type ('content/$definition/multiple')
function getContent(FluroDefinition $definition);

// Get a list of events and who attended them, to map to attendance records
function getEventsWithAttendees() : array;

// Get eventtrack subset that map to congregations (according to eventtrack-congregations.json.jq)
function getEventTrackCongregations() : array;

// Get JSON showing aggregated attendees of all events in an eventtrack
function getEventTrackAttendees() : array;
```

Also, implement a static jqQuery() method that invokes 'jq':

```php
function jqQuery(string $jqExpr, string $json): string
```

Create a class StaticFluroData inheriting from FluroData.

The class should have a constructor that takes args:

- $dataDirectory (e.g. 'fluroimporter/flurodata/importable')
- $includedRealms array
- $excludedRealms array

StaticFluroData->getTypeDefinition should be implemented by loading JSON from $dataDirectory/defined/$definition.json.

StaticFluroData->getContent(string $type) should be implemented by loading JSON from $dataDirectory/content/$definition.json

## Instantiate StaticFluroData instance

Now in fluroimporter.php:

Please instantiate a StaticFluroData object ($fluroData)  with $dataDirectory 'fluroimporter/flurodata/importable'.

Use $fluroData in all future code to access required JSON.


## Add 'extref' table

Once Fluro data is imported into Jethro, I would like to be able to find out which Fluro object created which Jethro
database row. To do this, please create a 'extref' database table with columns 'table_name', 'id' (int11) and 'externalid' (char24). The combination of 'table_name' and 'id' must be unique, and so must 'externalid'.  Whenever a record is created in one of these Jethro tables:
 - family
 - `_person`
 - `_person_group`
 - person_group_category
 - congregation
 - custom_field
 - service_component

a corresponding 'extref' database row should be created. For instance, if `_person` is created with id 100, from Fluro
record with `_id` 6141458669cd434095e00fe2, then insert an `extref` row with `table_name`=_person, `id`=100,
`externalid`=6141458669cd434095e00fe2.

## Create Group Categories

Fluro 'teams' map to Jethro groups, and each team object has a type - either the base 'Group / Team', or a subdefinition thereof ("Congregation Group", "Kids Groups", "Serving Team", "Mailing List" etc). We are going to create a Jethro 'group category' for each distinct team type, and then later the created group will go in the group category.

To create Group Categories: please read 'team' JSON, iterate through .definitions[].title (jq syntax) and
create a Group Category (person_group_category) for each, if one of that name does not already exist. Figure out how to
do this with code by reading views/view_0_add_group_category.class.php and superclasses. Refer to
db_objects/person_group_category.class.php to see what fields can be set (e.g. no 'created').

Add extref table rows with `definition:definitionName` as the externalid field value.

## Create custom fields 

Please read 'contactdetail' JSON, which defines custom field sets (safeMinistry, medicalInformation, etc). Iterate through .definitions[] (jq syntax - don't actually use jq). For each custom field definition record ($definition):
 - store 'title' as $customFieldGroupHeading
 - store 'definitionName' as $customFieldGroupDefinition
 - iterate over 'fields'. For each field $field:
 -- set $fieldName as $field.title
 -- set $fieldType to $field.type mapping date to date, string to text, boolean to select, reference to text
 -- set $fieldKey to $field.key
 -- create a `custom_field` from $fieldName and $fieldType, if custom field $fieldName does not already exist, refer to db_objects/custom_field.class.php to see what fields can be set. Specifically:
 --- If $title is set, set `custom_field.heading_before` to $title and then set $title to null.
 --- Add an extref row, setting externalid to "$customFieldGroupDefinition:$fieldKey". Note for humans: normally we would set $field._id here, but later when it comes to creating custom field values, we don't have that id, just the two bits of information above.
 --- If $fieldType is boolean, create 'Yes' and 'No' `custom_field_option` records for the `custom_field`.

## Import Groups

Next import groups (person_group) from 'team' JSON noting available fields to be set in db_objects/person_group.class.php.

Set categoryid to the value of getImportedGroupCategoryId(<json 'definition' value>), and implement that function with SQL (`select id from person_group_category pgc join extref using (id) where table_name='person_group_category' and externalid='definition:' || <json 'definition' value>`).
Set status to the JSON 'status' ('active' or 'archived').

Create an extref row with `_id` as the externalid.

## Import congregations

Create Jethro congregations from Fluro 'event tracks', obtained with $fluroData->getContent(FluroDefinition::eventtrack).

The Jethro congregation long_name and name should correspond to the eventtrack 'title' (with trailing ' Service' stripped if
present).
The Jethro congregation attendance_recording_days should always be Sunday (127 in the database). Meeting time can be inferred from the title (create a function).

Create an extref row setting externalid to the `_id`.

## Rename and edit groups associated with congregations

Create a renameCongregationGroups() function that:
 - iterates through imported congregations (join against the extref table to check)
 - for each congregation, call getCongregationGroup() to find its associated group
 - rename the group to "{$congregation['long_name']} Attendance".
 - set the `_person_group`'s `attendance_recording_days` field to 1 (this means that attendance may be recorded against the group on Sundays).

## Import families

Manually create a family with name '?' to map family-less contacts to, using SQL:

```sql
insert into family(family_name, status, created, creator, history) values ('?', 'current', now(), 1,
'a:1:{i:1762597709;s:27:\"Created by Tom Barrett (#1)\";}');
```
Store this family's ID in a variable.


Import Jethro `family` records from fluro family records ($fluroData->getContent(FluroDefinition::family), via a importFamilyFromRecord() function. Set the Jethro 'status' to getFamilyStatus(), a function that maps the Fluro family's 'status' field (passed in as arg), mapping 'active' to string 'current', and 'archived' to 'archived'.


## Import people

First, we'll need a 'Date of Birth' custom field. Please create one (SQL might be easiest) if it doesn't already exist,
with SQL:

```sql
INSERT INTO `custom_field` (name, `rank`, type, allow_multiple, show_add_family, searchable, heading_before,
divider_before, params, tooltip) VALUES ('Date of
Birth',0,'date','','1','','','','a:5:{s:10:\"allow_note\";b:0;s:16:\"allow_blank_year\";b:1;s:5:\"regex\";s:0:\"\";s:8:\"template\";s:0:\"\";s:11:\"allow_other\";b:0;}','');
```

Import Jethro `_person` records from fluro contacts ($fluroData->getContent(FluroDefinition::contact)).

Note that each contact has a status, 'active' or 'archived'. in a getPersonStatus() function, please map 'active' users to the id of 'Contact' via getContactId() , and 'archived' to the id of the person_status row with label 'Archived' (do this lookup in a getArchivedId function). Later on, once we have imported groups, we will alter the status.

Some Fluro contacts don't have a family (as can be seen with jq `cat fluroimporter/flurodata/importable/content/contact.json | jq 'map(select(.family | not)) | length`), and some claim to have a family record (e.g. person with `_id` 614167ef8256016d550e0ef4) that doesn't actually exist. Create a new stub Family for each person, using their last name as the family name (via createStubFamilyForFamilylessPerson). 

When setting gender, please create a getGender translate 'unknown' to '', via a getGender() function.

Each Fluro contact has a date of birth. Please populate the 'Date of Birth' custom field with this.

For the person's last name, apply the hard_trim() function to it (defined in general.php), and if the result is false, default to '<unset>'. This
is necessary because hard_trim() is called internally later anyway, and reduces '...' down to nothing, which breaks.

Calculate age from  dob  if present (using current date); fall back to  age  field if no  dob ; default to Adult if no
age info. Map to brackets: 18+ → Adult, 13-17 → High school, 5-12 → Primary, 3-4 → Infants, 2 → Preschool, 1 → Toddler,
 0 → Baby. This provides reasonable granularity without over-complicating.

 A note about phone numbers: Fluro may have more than one phoneNumber. Jethro has mobile_tel and work_tel. In a
 setPhoneNumbers() function please
 iterate through 'phoneNumbers' and for each ($phoneNum) figure out which field ('mobile_tel' or 'work_tel') to set as
 follows:
 - If $phoneNumber is 11 digits and starts with 614, replace 614 with 0 (this is converting an internationalized mobile
     number to local format).
 - if is_valid_phone_number($phoneNumber, $person->fields['mobile_tel']['formats']) is true, set 'mobile_tel'
 - if is_valid_phone_number($phoneNumber, $person->fields['work_tel']['formats']) is true, set 'work_tel'
 - otherwise throw an exception

When setting 'address_state', please set to the output of cleanupAddressState(), a new function that uppercases the
input and then applies some
mappings:
$replacementStates = {"AUSTRALIA":null,"NEW SOUTH WALES":"NSW","SYDNEY":"NSW","SIDNEY":"NSW","VICTORIA":"VIC"}

As always, create an extref table row mapping `_person.id` back to the Fluro contact `_id`.


## Import people custom field values

### getFluroFieldType function
First, create a function, getFluroFieldType($definitionName, $fieldKey), returning a string. Implement it by invoking jq:

```
cat fluroimporter/flurodata/importable/defined/contactdetail.json | jq '[.definitions[] | .definitionName as $dn | .fields[] | .key as $key |
.type as $type | ._id as $id | [$dn + ":" + $key, $type]] | map({key: .[0], value: .[1]}) | from_entries'
```
Parse the resulting JSON, which is an object. Look up key "$definitionName:$fieldKey" on the object, and return the 
value. The documentation should say: "Returns a Fluro type ('date', 'string', 'reference', 'boolean') for field
$fieldKey in details sheet $definitionName".


Next, create a importCustomFieldValues() function:

Get contactdetail data (`$fluroData->getContent(FluroDefinition::contactdetail)`), and for each $contactDetail record:
- Set $personExternalId to $detail['contact']['_id']
- Set $personId to getPersonWithExternalId($personExternalId)
- iterate through 'data' $data key-value pairs $k / $v:
-- set $customfieldID and $customfieldType to output of SQL 'select id, externalid from custom_field join extref using (id) where extref.table_name='custom_field' and externalid=$externalid'
-- Create a `custom_field_value`, referring to db_objects/custom_field_value.class.php for fields that can be set, and
specifically:
--- The 'personid' field should be set to $personId.
--- The 'fieldId' field should be set to $customfieldID
--- If $customfieldType is 'string', and $v is an array, set `value_text` to a string representation of the array. If $v is a
string, set `value_text` to $v.
-- If $customfieldType is 'date', set `value_date` to $v formatted to 'yyyy-mm-dd'.
-- If $customfieldType is 'boolean' then lookup the id of the `custom_field_option` with `fieldid` equal to $customfieldID and `value` equal to $v (do this in a function) and set `value_optionid` to that.
-- If $customfieldType is 'reference' then $v will be an array of strings or a string. Pass $v to a function, getPersonNames($v), and set `value_text` to the function output. In the function, if $v isn't an array, make it one, then iterate through $v,  calling getPersonWithExternalId() to get the `_person` id and then using SQL to get concat(first_name, ' ', last_name). Implode the results with ', '.


## Fix family names

For each imported `family` (i.e. rows with an extref table row), find the last name of each family member. If the last names are all the same, and the existing family_name is an integer, update the family_name.

### Create Group Membership Status Options

Fluro teams have 'assignments' that correspond to Jethro Group Membership Status Options.

Please get 'team' JSON again, call jqQuery('[.[].assignments[].title] | unique') on it, and create a
`person_group_membership_status` record (with SQL) for each (if a record with `label` does not already exist), incrementing `rank` and setting `is_default` to 0.


### Populate groups

At this point we have person_group and person records.

Create a new addPersonToGroup($groupId, $personJethroId, $groupMembershipStatusOptionId) function. Implement the function as SQL.

Create a populateGroups() function that iterates through 'team' JSON, and for each team:
 - sets local var $groupId to the id of the `_person_group` mapped to that team, looked up via the extref table.
     matching the team `_id`. If there is no match, throw an error - at this point we expect every Team to have a Person
     Group.
 - First we will add more people to the group who have special membership_status. To do this: Iterate through 'assignments' (jq syntax), and for each assignment set local var $groupMemberStatus to the 'title'
     field. Then iterate through that assignment's '.contacts[]._id' (jq syntax), and:
 -- set each to $groupMemberWithRoleExternalId.
 -- set $groupMemberWithRoleId to the output of a new
     getPersonWithExternalId(groupMemberWithRoleExternalId) function, implemented with a SQL lookup, failing if
     returning null.
 -- set $groupRole to a SQL lookup 'select id from  person_group_membership_status where label=$groupMemberStatus'.
 -- Finally, called addPersonToGroup($groupid, $groupMemberWithRoleId, $groupRole)
 - Secondly, iterate through 'provisionalMembers[]._id' (jq syntax), and:
 -- set a local `$personExternalId` var
 -- Set `$personJethroId` by invoking a function which accepts `$personExternalId` and does a sql `select id from _person join extref using (id) where table_name='_person' and externalid='$personExternalId'`
 -- Print a warning if `$personJethroId` is null (mention the team `_id`).
 -- Call addPersonToGroup($groupId, $personJethroId, 1) to set this regular member.

Create extref rows as needed.

## Populate congregations

### Create getCongregationGroup() function

Create a getCongregationGroup($congregationId) function. Implement it as follows:
 - look up $externalId as 'select externalid from congregation join extref using (id) where table_name='congregation' and id=$congregationId'. This will map to the eventtrack the congregation was created from.
 - Get eventtrack data (`$fluroData->getContent(FluroDefinition::eventtrack)`) and search for the entry with `_id` equal to $externalId. Call this $congregationEventTrack.
 - Look for the 'defaultExpectTeams' entry in $congregationEventTrack. Assert that there is just one node in it with `_type` field having value 'team'. Call this node's `_id` field value $groupExternalId.
 - Do a SQL search 'select id from `_person_group` join extref using (id) where table_name='_person_group' and externalid=$groupExternalId' and store the result as $groupId.
 - assert $groupId is not null and return it as the function result.

### Set imported people's congregations and status

Create a setPeoplesCongregationsAndStatus() function that sets each imported `_person`'s congregationid and status field
correctly. Utilize the 'congregation_group' view for this. The SQL is:


```sql
UPDATE _person AS p
JOIN (
	SELECT pgm.personid AS personid,
           cg.congregationid AS congregationid
    FROM congregation_group cg
    JOIN _person_group pg ON pg.id = cg.groupid
    JOIN person_group_membership pgm ON pgm.groupid = pg.id
) AS x
    ON p.id = x.personid
SET p.congregationid = x.congregationid, status=1;
```

### Import Songs

Create an importSongs() function, which loads song data via `$fluroData->getContent(FluroDefinition::song)`.

Please inspect the `service_component` table definition in mysql, and then the songs.json data (`cat
fluroimporter/flurodata/importable/content/song.json`), and infer a mapping from each JSON record to a service
component. Create the service component for each song by code if possible, otherwise by direct inserts into the
`service_component` table.

Create extref rows as needed.

### Import attendance records

Create an importAttendances() function, which loads event data from `$fluroData->getEventsWithAttendees()`.

Please run 'jq .[0] ./fluroimporter/flurodata/importable/event-attendees.json' to see the structure of the data. Each
top-level field is a 'event' data (a meeting of a _person_group), with 'attendees', which is a list of externalids of contacts that attended the event. 

Please import this event data into the attendance_record table. For each event, you may need to create multiple attendance_record rows (one per attendee per group). Each attendance_record database row needs:
 - `personid` - obtain this via `getPersonWithExternalId()` call for the event's attendee contacts.
 - `groupid` - obtain this via a new `getGroupsForEventTrack()` function specified below, passing in the event's .track._id value. This function returns an array of group IDs, so you'll need to iterate through them and create an attendance record for each group.
 - `present` is 1
 - `checkinid` will be null

The getGroupsForEventTrack() function must:
 - take param $eventTrack. This is the _id of a Fluro eventtrack.
 - return an array of group IDs (int[])
 - Get the eventtracks (FluroDefinition::eventtrack), and find $eventTrack
 - In the eventtrack look for that eventtrack's defaultExpectTeams node, which will contain one or more entries for Fluro teams associated with the eventtrack.
 - For each team entry with _type='team', get the team's _id field value. Search for it in the extref table. It should match a row of type '_person_group'. Add the matching id to the returned array of group IDs.


# Notes

Importing from Fluro is an imprecise business, and some fields may not map to anything in Jethro. Please ask questions,
and store the questions and answers for future runs in FAQ.md

Please put logical tasks into functions. Fail hard on any error, rather than keeping going, and don't catch exceptions.
Don't echo any output before calling init.php.
Throw a generic RuntimeException rather than calling die(). I want stacktraces!

