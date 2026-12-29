<?php

/**
 * @module Calendars
 */
class Calendars_Exception_Join extends Q_Exception
{
	/**
	 * Thrown when somebody tries to join an event online and cannot: they are not going, they attend in person,
	 * they have not paid, or it is too early or too late. The message says which.
	 * @class Calendars_Exception_Join
	 * @constructor
	 * @extends Q_Exception
	 * @param {string} $message
	 * @param {string} $reason
	 */
};

Q_Exception::add('Calendars_Exception_Join', '{{message}}');
