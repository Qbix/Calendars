<?php

/**
 * Suggest a brand from the address of a website the provider has. Nothing is saved: the editor shows the
 * suggestion, and the provider saves it with PUT.
 * @class HTTP Calendars provider
 * @method POST
 * @param {array} $_REQUEST
 * @param {string} $_REQUEST.providerId
 * @param {string} $_REQUEST.site An http or https address
 * @return {array} The slot "brand"
 */
function Calendars_provider_post($params)
{
	$user = Users::loggedInUser(true);
	$r = array_merge($_REQUEST, $params);
	$providerId = Calendars_Provider::checkId(Q::ifset($r, 'providerId', null));
	if (!Calendars_Provider::canEdit($user->id, $providerId)) {
		throw new Users_Exception_NotAuthorized();
	}
	Q_Response::setSlot('brand', Calendars_Provider::suggestBrand(Q::ifset($r, 'site', '')));
}
