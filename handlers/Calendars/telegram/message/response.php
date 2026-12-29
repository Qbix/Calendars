<?php

/**
 * The bot's answer to a message. The Telegram plugin calls this for the app because the app's
 * Users/apps/telegram/{appId}/module is "Calendars". What it does not handle goes to the Telegram plugin's own
 * handler, which knows about links that carry an invitation.
 *
 * @event Calendars/telegram/message/response
 * @param {array} $params appId, update, updateType
 */
function Calendars_telegram_message_response($params)
{
	if (!Calendars_Telegram::handleMessage($params)) {
		Q::event('Telegram/telegram/message/response', $params);
	}
}
