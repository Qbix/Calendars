<?php

/**
 * The directory page. Route: Calendars/find
 * @return {string}
 */
function Calendars_find_response_content()
{
	Q_Response::addStylesheet('{{Calendars}}/css/directory.css');
	return Q::view('Calendars/content/find.php');
}
