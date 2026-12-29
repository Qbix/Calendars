<?php

/**
 * Stop following a provider.
 * @class HTTP Calendars follow
 * @method DELETE
 * @param {array} $_REQUEST The same as POST
 * @return {array} The slot "following"
 */
function Calendars_follow_delete($params)
{
	$user = Users::loggedInUser(true);
	$providerId = Calendars_Alerts::providerFromRequest(array_merge($_REQUEST, $params));
	Calendars_Alerts::unfollow($user->id, $providerId);
	Q_Response::setSlot('following', Calendars_Alerts::followStatus($user->id, $providerId));
}
