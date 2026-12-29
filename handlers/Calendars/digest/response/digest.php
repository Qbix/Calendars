<?php

/**
 * How often the logged in user hears of new services.
 * @return {array} frequency ("off", "daily" or "weekly"), choices
 */
function Calendars_digest_response_digest($params)
{
	$user = Users::loggedInUser(true);
	return array(
		'frequency' => Calendars_Digest::get($user->id)['frequency'],
		'choices' => array_keys(Calendars_Digest::periods())
	);
}
