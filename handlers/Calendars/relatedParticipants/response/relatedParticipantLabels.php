<?php

/**
 * The labels that apply to an event, an availability or a service: what to call the people and animals a
 * customer can bring, such as Kids or Pets. See Calendars_RelatedParticipants::labels.
 *
 * @param {string} [$_REQUEST.publisherId] The publisher of the stream to look up. With "streamName".
 * @param {string} [$_REQUEST.streamName] Without both, the site's default labels are returned.
 * @return {array} A map from kind to array('singular', 'plural', 'icon', 'priceFactor', 'max')
 */
function Calendars_relatedParticipants_response_relatedParticipantLabels($params)
{
	$params = array_merge($_REQUEST, $params);
	$context = null;
	if (!empty($params['publisherId']) and !empty($params['streamName'])) {
		$user = Users::loggedInUser();
		$context = Streams::fetchOne($user ? $user->id : '', $params['publisherId'], $params['streamName']);
	}
	return Calendars_RelatedParticipants::labels($context);
}
