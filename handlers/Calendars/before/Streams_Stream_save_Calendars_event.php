<?php

/**
 * Refuses a change to the title or description of an event
 * whose host promised they would not change.
 */
function Calendars_before_Streams_Stream_save_Calendars_event($params)
{
	$stream = $params['stream'];
	if (!$stream->wasRetrieved()) {
		return;
	}
	foreach (array('title' => 'title', 'content' => 'description') as $field => $section) {
		if (array_key_exists($field, $params['modifiedFields'])
		and $params['modifiedFields'][$field] !== Q::ifset($stream->fieldsOriginal, $field, null)
		and Calendars_Edit::isLocked($stream, $section)) {
			throw new Users_Exception_NotAuthorized();
		}
	}
}
