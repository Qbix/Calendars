<?php

/**
 * @module Calendars
 */
class Calendars_Exception_DealClosed extends Q_Exception
{
	/**
	 * Thrown when somebody books an event that needs a minimum of people and whose time to decide has passed,
	 * or that failed. The message says which.
	 * @class Calendars_Exception_DealClosed
	 * @constructor
	 * @extends Q_Exception
	 * @param {string} $message
	 */
};

Q_Exception::add('Calendars_Exception_DealClosed', '{{message}}');
