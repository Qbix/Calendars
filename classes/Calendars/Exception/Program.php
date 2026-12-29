<?php

/**
 * @module Calendars
 */
class Calendars_Exception_Program extends Q_Exception
{
	/**
	 * Thrown when a program of rounds cannot be started or changed: the event has no room of its own, a program is
	 * running already or is not running, there is nobody to group, or the plan does not fit in a stream. The message says which.
	 * @class Calendars_Exception_Program
	 * @constructor
	 * @extends Q_Exception
	 * @param {string} $message
	 * @param {string} $reason
	 */
};

Q_Exception::add('Calendars_Exception_Program', '{{message}}');
