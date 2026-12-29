<?php

/**
 * Follow a provider: be told when they publish a new availability.
 * @class HTTP Calendars follow
 * @method POST
 * @param {array} $_REQUEST
 * @param {string} [$_REQUEST.providerId] The user or community whose services to follow
 * @param {string} [$_REQUEST.publisherId] Or the publisher of a service, availability or event, whose provider it is
 * @param {string} [$_REQUEST.streamName] Used with publisherId
 * @return {array} The slot "following", as the GET handler gives it
 */
function Calendars_follow_post($params)
{
	$user = Users::loggedInUser(true);
	$providerId = Calendars_Alerts::providerFromRequest(array_merge($_REQUEST, $params));
	Calendars_Alerts::follow($user->id, $providerId);
	Q_Response::setSlot('following', Calendars_Alerts::followStatus($user->id, $providerId));
}
