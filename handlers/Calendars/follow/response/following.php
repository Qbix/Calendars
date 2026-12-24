<?php

/**
 * Whether the logged in user follows a provider.
 * @param {array} $_REQUEST providerId, or publisherId and streamName of a service, availability or event
 * @return {array} array(providerId, following, self). A stream with no provider answers with a null providerId and self true, which hides the button
 */
function Calendars_follow_response_following($params)
{
	$user = Users::loggedInUser();
	$request = array_merge($_REQUEST, $params);
	try {
		$providerId = Calendars_Alerts::providerFromRequest($request);
	} catch (Q_Exception_RequiredField $e) {
		// an event that nobody offered as a service, such as one an organizer made directly, has no provider to follow
		if (empty($request['providerId']) and !empty($request['publisherId']) and !empty($request['streamName'])) {
			return array('providerId' => null, 'name' => null, 'following' => false, 'self' => true, 'followers' => 0);
		}
		throw $e;
	}
	return Calendars_Alerts::followStatus($user ? $user->id : null, $providerId);
}
