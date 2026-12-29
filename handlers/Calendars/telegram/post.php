<?php

/**
 * Start connecting Telegram: make the link that opens the bot, which connects that chat to the logged in user
 * when they press Start there.
 * @class HTTP Calendars telegram
 * @method POST
 * @return {array} The slot "telegram", with "link" added: the address to open
 */
function Calendars_telegram_post($params)
{
	$user = Users::loggedInUser(true);
	$status = Calendars_Telegram::status($user->id);
	if ($status['enabled']) {
		$status['link'] = Calendars_Telegram::link($user);
	}
	Q_Response::setSlot('telegram', $status);
}
