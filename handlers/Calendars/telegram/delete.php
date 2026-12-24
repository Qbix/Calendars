<?php

/**
 * Disconnect Telegram from the logged in user
 * @class HTTP Calendars telegram
 * @method DELETE
 * @return {array} The slot "telegram"
 */
function Calendars_telegram_delete($params)
{
	$user = Users::loggedInUser(true);
	Calendars_Telegram::unlink($user->id);
	Q_Response::setSlot('telegram', Calendars_Telegram::status($user->id));
}
