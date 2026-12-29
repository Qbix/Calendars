<?php

/**
 * Title for the directory page.
 * @return {string}
 */
function Calendars_find_response_title()
{
	$text = Q_Text::get('Calendars/content');
	return Q::ifset($text, 'directory', 'Title', 'Find services');
}
