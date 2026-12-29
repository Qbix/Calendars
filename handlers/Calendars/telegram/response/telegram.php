<?php

/**
 * Whether the logged in user connected Telegram, and whether this site has a bot at all.
 * @return {array} enabled, linked, botUsername, url
 */
function Calendars_telegram_response_telegram($params)
{
	$user = Users::loggedInUser(true);
	return Calendars_Telegram::status($user->id);
}
