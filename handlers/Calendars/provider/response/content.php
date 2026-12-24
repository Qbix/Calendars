<?php

/**
 * The page of a provider. Route: Calendars/provider/:providerId
 * The element around the tool carries the provider's colors and font as CSS custom properties, so they apply to this page only.
 * @return {string}
 */
function Calendars_provider_response_content()
{
	$uri = Q_Dispatcher::uri();
	$providerId = Calendars_Provider::checkId(Q::ifset($_REQUEST, 'providerId', $uri->providerId));
	$user = Users::loggedInUser();
	$page = Calendars_Provider::export($providerId, $user ? $user->id : null);
	Q_Response::addStylesheet('{{Calendars}}/css/provider.css');
	return Q::view('Calendars/content/provider.php', array(
		'providerId' => $providerId,
		'style' => $page['style'],
		'name' => $page['name']
	));
}
