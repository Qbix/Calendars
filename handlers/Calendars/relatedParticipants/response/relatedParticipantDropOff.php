<?php

/**
 * Whether a customer leaves the related participants (kids at a daycare, a dog at a groomer) and takes no
 * place of their own, for an event, an availability or a service. See Calendars_RelatedParticipants::dropOff.
 *
 * @param {string} [$_REQUEST.publisherId] The publisher of the stream to look up. With "streamName".
 * @param {string} [$_REQUEST.streamName] Without both, the site's default applies.
 * @return {boolean}
 */
function Calendars_relatedParticipants_response_relatedParticipantDropOff($params)
{
	$params = array_merge($_REQUEST, $params);
	$context = null;
	if (!empty($params['publisherId']) and !empty($params['streamName'])) {
		$user = Users::loggedInUser();
		$context = Streams::fetchOne($user ? $user->id : '', $params['publisherId'], $params['streamName']);
	}
	return Calendars_RelatedParticipants::dropOff($context);
}
