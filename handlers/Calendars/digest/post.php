<?php

/**
 * Choose how often to hear of new services: as each one appears ("off"), once a day or once a week.
 * @class HTTP Calendars digest
 * @method POST
 * @param {array} $_REQUEST
 * @param {string} $_REQUEST.frequency "off", "daily" or "weekly"
 * @return {array} The slot "digest"
 */
function Calendars_digest_post($params)
{
	$user = Users::loggedInUser(true);
	$r = array_merge($_REQUEST, $params);
	Q_Valid::requireFields(array('frequency'), $r, true);
	$state = Calendars_Digest::set($user->id, (string)$r['frequency']);
	Q_Response::setSlot('digest', array(
		'frequency' => $state['frequency'],
		'choices' => array_keys(Calendars_Digest::periods())
	));
}
