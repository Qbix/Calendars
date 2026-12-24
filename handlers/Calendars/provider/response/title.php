<?php

/**
 * Title for the page of a provider: their name.
 * @return {string}
 */
function Calendars_provider_response_title()
{
	$uri = Q_Dispatcher::uri();
	return Calendars_Provider::name(Calendars_Provider::checkId(Q::ifset($_REQUEST, 'providerId', $uri->providerId)));
}
