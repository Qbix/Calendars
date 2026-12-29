<?php

/**
 * Change a provider's page. The provider may, and so may an administrator of the community when the provider is one.
 * @class HTTP Calendars provider
 * @method PUT
 * @param {array} $_REQUEST
 * @param {string} $_REQUEST.providerId
 * @param {string} [$_REQUEST.tagline]
 * @param {string} [$_REQUEST.about]
 * @param {array|string} [$_REQUEST.brand] The fields to change, as an array or as JSON: accent, ink, background, font,
 *  site, and logo and cover (a data address of an image, or an empty string to remove it)
 * @return {array} The slot "provider", as the GET handler gives it
 */
function Calendars_provider_put($params)
{
	$user = Users::loggedInUser(true);
	$r = array_merge($_REQUEST, $params);
	$providerId = Calendars_Provider::checkId(Q::ifset($r, 'providerId', null));
	$fields = array_intersect_key($r, array_flip(array('tagline', 'about', 'brand')));
	if (isset($fields['brand']) and is_string($fields['brand'])) {
		$fields['brand'] = json_decode($fields['brand'], true);
		if (!is_array($fields['brand'])) {
			throw new Q_Exception_WrongType(array('field' => 'brand', 'type' => 'array or JSON'));
		}
	}
	Calendars_Provider::update($user->id, $providerId, $fields);
	Q_Response::setSlot('provider', Calendars_Provider::page($providerId, $user->id));
}
