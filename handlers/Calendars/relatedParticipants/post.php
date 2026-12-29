<?php

/**
 * Saves a related participant (a kid, a pet, or whatever the organizer calls them) for the logged-in user,
 * or removes one.
 *
 * @param {string} [$_REQUEST.name] The related participant's name. With "kind", adds one.
 * @param {string} [$_REQUEST.kind] A kind from the labels that apply, such as "child" or "pet"
 * @param {string} [$_REQUEST.publisherId] With "streamName", the event, availability or service whose labels
 *  say which kinds are allowed. Without them the site's default labels do.
 * @param {string} [$_REQUEST.streamName]
 * @param {string} [$_REQUEST.remove] The stream name of a related participant to remove instead
 * @return {array} Fills the "relatedParticipants" slot with the user's related participants after the change
 */
function Calendars_relatedParticipants_post($params)
{
	$params = array_merge($_REQUEST, $params);
	$user = Users::loggedInUser(true);
	$userId = $user->id;
	if (!empty($params['remove'])) {
		Calendars_RelatedParticipants::remove($userId, $params['remove']);
	} else {
		Q_Valid::requireFields(array('name', 'kind'), $params, true);
		$context = null;
		if (!empty($params['publisherId']) and !empty($params['streamName'])) {
			$context = Streams::fetchOne($userId, $params['publisherId'], $params['streamName'], true);
		}
		Calendars_RelatedParticipants::add(
			$userId, $params['name'], $params['kind'],
			array_keys(Calendars_RelatedParticipants::labels($context))
		);
	}
	Q_Response::setSlot('relatedParticipants', Calendars_RelatedParticipants::forUser($userId));
}
