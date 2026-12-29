<?php

/**
 * A provider's page with its brand, services and reviews.
 * @param {array} $_REQUEST providerId
 * @return {array} What Calendars_Provider::page() gives
 */
function Calendars_provider_response_provider($params)
{
	$user = Users::loggedInUser();
	$providerId = Calendars_Provider::checkId(Q::ifset($_REQUEST, 'providerId', Q::ifset($params, 'providerId', null)));
	return Calendars_Provider::page($providerId, $user ? $user->id : null);
}
