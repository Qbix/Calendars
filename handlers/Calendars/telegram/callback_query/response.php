<?php

/**
 * What happens when a person presses one of the buttons that the bot sent. Buttons that are not the Calendars ones
 * go to the Telegram plugin's own handler, which answers the buttons of an invitation.
 *
 * @event Calendars/telegram/callback_query/response
 * @param {array} $params appId, update, updateType
 */
function Calendars_telegram_callback_query_response($params)
{
	if (!Calendars_Telegram::handleCallback($params)) {
		Q::event('Telegram/telegram/callback_query/response', $params);
	}
}
