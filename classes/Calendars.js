"use strict";
/*jshint node:true */
/**
 * Calendars plugin
 * @module Calendars
 * @main Calendars
 */
var Q = require('Q');

/**
 * Static methods for the Calendars model
 * @class Calendars
 * @extends Base.Calendars
 * @static
 */
function Calendars() { }
module.exports = Calendars;

var Streams_Message = Q.require('Streams/Message');

Streams_Message.define('Calendars/going', function () {}, {
	goingText: function (language) {
		var going = this.getInstruction('going') || 'yes';
		var key = going === 'no' ? 'NotGoingTo'
			: (going === 'maybe' ? 'MaybeGoingTo' : 'GoingTo');
		var result = Q.getObject(["event", "tool", key], _text(language));
		var bringing = this.getInstruction('bringing');
		return bringing
			? result.trim() + ' ' + _text(language).notifications.AndBringing.interpolate({ items: bringing }) + ':'
			: result;
	}
});


/**
 * Text in the given language, with English for anything not translated yet
 */
function _text(language) {
	var result = {};
	['en', language || 'en'].forEach(function (l) {
		try {
			Q.extend(result, 10, Q.Text.get("Calendars/content", { language: l }));
		} catch (e) {} // no file for this language
	});
	return result;
}

function _name(avatar, fallback) {
	return (avatar && avatar.displayName && avatar.displayName()) || fallback || '';
}

function _when(message, language) {
	var startTime = message.getInstruction('startTime');
	if (!startTime) return '';
	var options = { weekday: 'long', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' };
	var zone = message.getInstruction('timezoneName');
	if (zone) options.timeZone = zone;
	try {
		return new Intl.DateTimeFormat(language || 'en', options).format(new Date(startTime * 1000));
	} catch (e) {
		delete options.timeZone;
		return new Intl.DateTimeFormat('en', options).format(new Date(startTime * 1000));
	}
}

/**
 * Each of these message types can say what happened, for emails, SMS and push.
 * Templates call message.subject and message.sentence
 */
function _define(type, key, params) {
	Streams_Message.define(type, function () {}, {
		subject: function (language, avatar) {
			var n = _text(language).notifications;
			return (n[key + 'Subject'] || '').interpolate(params.call(this, language, avatar));
		},
		sentence: function (language, avatar) {
			var n = _text(language).notifications;
			return (n[key] || '').interpolate(params.call(this, language, avatar));
		},
		linkText: function (language) {
			return _text(language).notifications.ViewEvent;
		}
	});
}

_define('Calendars/bring/claimed', 'BringClaimed', function (language, avatar) {
	return {
		name: _name(avatar),
		items: this.getInstruction('items'),
		title: this.getInstruction('eventTitle')
	};
});

_define('Calendars/bring/removed', 'BringRemoved', function () {
	return {
		item: this.getInstruction('item'),
		title: this.getInstruction('eventTitle')
	};
});

_define('Calendars/event/cancelled', 'Cancelled', function (language) {
	return {
		title: this.getInstruction('eventTitle'),
		when: _when(this, language)
	};
});

Streams_Message.define('Calendars/event/changed', function () {}, {
	subject: function (language) {
		return _text(language).notifications.ChangedSubject.interpolate({
			title: this.getInstruction('eventTitle')
		});
	},
	sentence: function (language) {
		var text = _text(language);
		var n = text.notifications;
		var changes = this.getInstruction('changes') || {};
		var parts = [n.ChangedIntro.interpolate({ title: this.getInstruction('eventTitle') })];
		var others = [];
		for (var section in changes) {
			if (section === 'time') {
				parts.push(n.ChangedTime.interpolate({ when: _when(this, language) }));
			} else if (section === 'location') {
				parts.push(n.ChangedPlace.interpolate({ venue: this.getInstruction('venue') }));
			} else {
				others.push(Q.getObject(['event', 'edit', 'sections', section], text)
					|| Q.getObject(['sections', section], n) || section);
			}
		}
		if (others.length) {
			parts.push(n.ChangedOther.interpolate({ list: others.join(', ') }));
		}
		if (changes.time || changes.location) {
			parts.push(n.PleaseConfirm);
		}
		return parts.join(' ');
	},
	linkText: function (language) {
		return _text(language).notifications.ViewEvent;
	}
});
