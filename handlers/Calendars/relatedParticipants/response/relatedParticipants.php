<?php

/**
 * The logged-in user's saved related participants, for the reservation sheet.
 * @return {array} Each has "publisherId", "streamName", "title" and "kind"
 */
function Calendars_relatedParticipants_response_relatedParticipants($params)
{
	$user = Users::loggedInUser();
	return $user ? Calendars_RelatedParticipants::forUser($user->id) : array();
}
