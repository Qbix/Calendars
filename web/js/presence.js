/**
 * Calendars.Presence: the page's side of the signed record of when a person was at an online event, and for how much of it.
 *
 * While a person is in the room, a Session sends the server a heartbeat every few seconds. That alone gives the join and
 * leave times and the time between. When the event also asks for measurements, the Session watches the camera on this
 * device, and what leaves the device is a few numbers, never the video:
 *
 *   face       1 while a face is in front of the camera (Users.Faces, BlazeFace). This works with the eye tracking off.
 *   attention  1 while the tab is visible and has focus, a face is there if the camera is watched, and the gaze, when it
 *              is followed (Users.Eyes, WebGazer), is on the target rectangle or near it
 *   match      0 to 1: how close the face is to the one enrolled with the profile picture. 0.5 is the distance under
 *              which the two are taken to be the same person (the config Calendars/presence/matchThreshold). The
 *              template is compared on the device, and the server never sees a face.
 *
 * Once a second the numbers go over the data channel of the room, to the people who run the event only (the server names
 * them in settings.viewers), as a "presence" message {f, a, m}. Every beat to the server carries the seconds of each
 * since the last beat, and the server caps them at the time that went by. See Calendars_Presence.
 *
 * What takes the measurements is a source: an object with start(callback), stop() and measure(), which answers
 * {ready, face, gaze, match}, each of face, gaze and match being null where it is not measured. Presence.cameraSource
 * is the one that uses the camera. A page may give another with the source option, for a test or a different detector.
 *
 * @module Calendars
 * @class Calendars.Presence
 */
(function (Q, $, window, undefined) {

var Calendars = Q.Calendars;
var Presence = Calendars.Presence = {};

/**
 * Called with {userId, f, a, m, at} for each live message that comes over the data channel, on the page of a person who runs the event
 * @event onLive
 */
Presence.onLive = new Q.Event();

/**
 * The distance between two face templates
 * @method distance
 * @static
 * @param {Array} a
 * @param {Array} b
 * @return {Number} The Euclidean distance, or Infinity if they cannot be compared
 */
Presence.distance = function (a, b) {
	if (!a || !b || a.length !== b.length || !a.length) {
		return Infinity;
	}
	var sum = 0;
	for (var i = 0; i < a.length; ++i) {
		var d = a[i] - b[i];
		sum += d * d;
	}
	return Math.sqrt(sum);
};

/**
 * How close a distance is to being the same person, from 0 to 1, where 0.5 is the threshold
 * @method score
 * @static
 * @param {Number} distance
 * @param {Number} threshold
 * @return {Number}
 */
Presence.score = function (distance, threshold) {
	if (!isFinite(distance) || !(threshold > 0)) {
		return 0;
	}
	return Math.max(0, Math.min(1, 1 - distance / (2 * threshold)));
};

/**
 * The face template enrolled with the profile picture of a person, which only that person can read
 * @method template
 * @static
 * @param {String} userId
 * @param {Function} callback Called with the template (an array of numbers), or null if there is none
 */
Presence.template = function (userId, callback) {
	// asked of the server every time: the picture, and so the template, may have changed since the page last asked
	Q.Streams.get.forget && Q.Streams.get.forget(userId, 'AI/face/template');
	Q.Streams.get(userId, 'AI/face/template', function (err) {
		var stream = this;
		var data = null;
		if (!err && stream && stream.fields && stream.fields.content) {
			try {
				data = JSON.parse(stream.fields.content);
			} catch (e) {}
		}
		callback(data && data.d && data.d.length ? data.d : null);
	});
};

/**
 * The part of a page that is the target of the gaze, as a rectangle widened by a margin
 * @method gazeRectangle
 * @static
 * @param {Element|String} [target] An element or selector. The whole window if there is none.
 * @param {Number} [margin=0.25] The share of the size added on each side
 * @return {Object} left, top, right, bottom
 */
Presence.gazeRectangle = function (target, margin) {
	margin = margin == null ? 0.25 : margin;
	var element = typeof target === 'string' ? document.querySelector(target) : target;
	if (!element) {
		return {left: 0, top: 0, right: window.innerWidth, bottom: window.innerHeight};
	}
	var r = element.getBoundingClientRect();
	var w = r.width * margin;
	var h = r.height * margin;
	return {left: r.left - w, top: r.top - h, right: r.right + w, bottom: r.bottom + h};
};

/**
 * The source of measurements that uses the camera on this device
 * @method cameraSource
 * @static
 * @param {Object} options
 * @param {Array} options.track Which of "face", "attention" and "match" are measured
 * @param {Array} [options.template] The enrolled template, for "match"
 * @param {Number} [options.matchThreshold=0.6]
 * @param {Boolean} [options.followGaze=false] Follow the eyes, which has to be calibrated; or else attention is the tab alone
 * @param {Element|String} [options.gazeTarget] The rectangle the person should look at
 * @return {Object} A source
 */
Presence.cameraSource = function (options) {
	var o = options || {};
	var track = o.track || [];
	var threshold = o.matchThreshold || 0.6;
	var faces = null, eyes = null;
	var state = {ready: false, face: null, gaze: null, match: null, error: null};
	var matchTimer = null;

	function descriptor(video, callback) {
		var api = window.faceapi;
		api.detectSingleFace(video, new api.SsdMobilenetv1Options({minConfidence: 0.5}))
			.withFaceLandmarks().withFaceDescriptor().then(function (result) {
				callback(result ? Array.prototype.slice.call(result.descriptor) : null);
			}).catch(function () {
				callback(null);
			});
	}

	function startMatch() {
		var base = Q.interpolateUrl('{{Streams}}/js/face-api');
		Q.addScript(base + '/dist/face-api.min.js', function () {
			var api = window.faceapi;
			var weights = Q.url(base + '/weights');
			Promise.all([
				api.nets.ssdMobilenetv1.loadFromUri(weights),
				api.nets.faceLandmark68Net.loadFromUri(weights),
				api.nets.faceRecognitionNet.loadFromUri(weights)
			]).then(function () {
				matchTimer = setInterval(function () {
					var video = faces && faces.videoElement;
					if (!video || !state.face || video.readyState < 2) {
						state.match = state.face ? state.match : 0;
						return;
					}
					descriptor(video, function (d) {
						state.match = d ? Presence.score(Presence.distance(d, o.template), threshold) : 0;
					});
				}, 3000);
			}).catch(function (e) {
				state.error = e;
			});
		});
	}

	return {
		start: function (callback) {
			var wantFace = track.indexOf('face') >= 0 || track.indexOf('match') >= 0 || track.indexOf('attention') >= 0;
			var done = false;
			function ready() {
				if (!done) {
					done = true;
					state.ready = true;
					callback && callback(null);
				}
			}
			if (!wantFace && !o.followGaze) {
				return ready();
			}
			Q.ensure('Q.Users.Faces', function () {
				faces = new Q.Users.Faces({debounce: 2});
				faces.onEnter.set(function () { state.face = true; }, 'Calendars/presence');
				faces.onLeave.set(function () { state.face = false; }, 'Calendars/presence');
				faces.start(function () {
					state.face = false;
					ready();
				});
				if (track.indexOf('match') >= 0 && o.template) {
					startMatch();
				}
				if (o.followGaze) {
					Q.ensure('Q.Users.Eyes', function () {
						eyes = new Q.Users.Eyes();
						eyes.onMove.set(function (data) {
							var r = Presence.gazeRectangle(o.gazeTarget);
							state.gaze = data.x >= r.left && data.x <= r.right && data.y >= r.top && data.y <= r.bottom;
						}, 'Calendars/presence');
						eyes.start();
					});
				}
				// a camera that does not open should not hold the beats back
				setTimeout(ready, 8000);
			});
		},
		stop: function () {
			clearInterval(matchTimer);
			faces && faces.stop();
			eyes && eyes.stop();
		},
		measure: function () {
			return {
				ready: state.ready,
				face: track.indexOf('face') >= 0 || track.indexOf('match') >= 0 || track.indexOf('attention') >= 0 ? state.face : null,
				gaze: o.followGaze ? state.gaze : null,
				match: track.indexOf('match') >= 0 && o.template ? state.match : null
			};
		}
	};
};

/**
 * The source for an event's settings. A page or a test that wants another detector replaces this.
 * @method sourceFor
 * @static
 * @param {Object} settings The settings the server gave: track, matchThreshold
 * @param {Object} [extra] template (the enrolled face), followGaze and gazeTarget
 * @return {Object} A source
 */
Presence.sourceFor = function (settings, extra) {
	if (!settings.track || !settings.track.length) {
		return Presence.nullSource();
	}
	return Presence.cameraSource(Q.extend({track: settings.track, matchThreshold: settings.matchThreshold}, extra));
};

/**
 * A source that measures nothing and is ready at once: for an event that records only when people came and left
 * @method nullSource
 * @static
 * @return {Object}
 */
Presence.nullSource = function () {
	return {
		start: function (callback) { callback && callback(null); },
		stop: function () {},
		measure: function () { return {ready: false, face: null, gaze: null, match: null}; }
	};
};

/**
 * Calibrate the eye tracking: nine dots, each looked at and clicked three times, which is how WebGazer learns where the
 * screen is. The window may have moved since the last time, so it is asked each time the tracking starts.
 * @method calibrate
 * @static
 * @param {Function} done Called when every dot is done, or when the person skips
 * @param {Object} [text] Calibrate and Skip
 */
Presence.calibrate = function (done, text) {
	text = text || {};
	var needed = 3;
	var $overlay = $('<div class="Calendars_presence_calibrate"></div>').appendTo('body');
	var remaining = 9;
	function finish() {
		$overlay.remove();
		done && done();
	}
	$('<p class="Calendars_presence_calibrate_text"></p>').text(text.Calibrate || 'Look at each dot and click it three times').appendTo($overlay);
	$('<button type="button" class="Q_button Calendars_presence_calibrate_skip"></button>')
		.text(text.Skip || 'Skip').on(Q.Pointer.fastclick, finish).appendTo($overlay);
	[10, 50, 90].forEach(function (top) {
		[10, 50, 90].forEach(function (left) {
			var clicks = 0;
			var $dot = $('<button type="button" class="Calendars_presence_calibrate_dot"></button>')
				.css({top: top + '%', left: left + '%'}).appendTo($overlay);
			$dot.on(Q.Pointer.fastclick, function () {
				var webgazer = window.webgazer;
				var rect = this.getBoundingClientRect();
				if (webgazer && webgazer.recordScreenPosition) {
					webgazer.recordScreenPosition(rect.left + rect.width / 2, rect.top + rect.height / 2, 'click');
				}
				if (++clicks >= needed) {
					$dot.addClass('Calendars_presence_calibrate_done').prop('disabled', true);
					if (--remaining === 0) {
						finish();
					}
				} else {
					$dot.attr('data-clicks', clicks);
				}
				return false;
			});
		});
	});
};

/**
 * A person's presence in a room, from coming in to leaving
 * @class Calendars.Presence.Session
 * @constructor
 * @param {Object} options
 * @param {String} options.publisherId The event's publisher
 * @param {String} options.eventId The last part of the event's stream name
 * @param {Object} options.settings What the server says to measure: track, beatSeconds, viewers
 * @param {Object} [options.source] Where the measurements come from, by default the camera for the settings
 * @param {Function} [options.conference] Returns the conference whose data channels carry the live numbers
 * @param {Function} [options.onLive] Called with {userId, f, a, m, at} for each live message received
 * @param {Function} [options.onBeat] Called with the status after each beat
 */
var Session = Presence.Session = function (options) {
	this.options = Q.extend({}, Session.defaults, options);
	var s = this.options.settings || {};
	this.track = {};
	var self = this;
	(s.track || []).forEach(function (what) {
		self.track[what] = true;
	});
	this.zero();
	this.run = 0;
	this.best = 0;
	this.live = null;
	this.running = false;
	this.history = [];
};

Session.defaults = {tickMs: 1000};

Session.prototype.zero = function () {
	this.acc = {covered: 0, face: 0, attention: 0, match: 0};
};

/**
 * Start measuring, beating and sending the live numbers
 * @method start
 * @param {Function} [callback]
 */
Session.prototype.start = function (callback) {
	var self = this;
	var o = this.options;
	if (this.running) {
		return;
	}
	this.running = true;
	this.source = o.source || Presence.nullSource();
	this.source.start(function () {
		if (!self.running) {
			return;
		}
		self.tickTimer = setInterval(function () { self.tick(); }, o.tickMs);
		callback && callback();
	});
	var seconds = (o.settings && o.settings.beatSeconds) || 15;
	this.beatTimer = setInterval(function () { self.beat(); }, seconds * 1000);
	this.listen();
	this.beat();
	this.onHide = function () { self.stop(); };
	window.addEventListener('pagehide', this.onHide);
};

/**
 * Take one second's measurements
 * @method tick
 */
Session.prototype.tick = function () {
	var m = this.source.measure();
	if (!m.ready) {
		return;
	}
	var tab = document.visibilityState !== 'hidden' && (!document.hasFocus || document.hasFocus());
	var face = m.face === true;
	var attentive = tab && m.face !== false && m.gaze !== false;
	var acc = this.acc;
	acc.covered += 1;
	if (this.track.face && face) {
		acc.face += 1;
	}
	if (this.track.attention && attentive) {
		acc.attention += 1;
	}
	if (this.track.match && face && m.match !== null && m.match >= 0.5) {
		acc.match += 1;
	}
	this.run = face ? this.run + 1 : 0;
	this.best = Math.max(this.best, this.run);
	this.live = {
		f: this.track.face || this.track.match || this.track.attention ? (face ? 1 : 0) : null,
		a: this.track.attention ? (attentive ? 1 : 0) : null,
		m: this.track.match && m.match !== null ? Math.round(m.match * 100) / 100 : null
	};
	this.history.push(this.live);
	if (this.history.length > 600) {
		this.history.shift();
	}
	this.sendLive();
};

/**
 * Send the numbers of this second over the data channel, only to the people who run the event
 * @method sendLive
 */
Session.prototype.sendLive = function () {
	var o = this.options;
	var viewers = (o.settings && o.settings.viewers) || [];
	var conference = o.conference && o.conference();
	var lib = conference && conference.getWebrtcSignalingLib && conference.getWebrtcSignalingLib();
	if (!viewers.length || !lib || !this.live) {
		return;
	}
	var message = JSON.stringify({type: 'presence', content: this.live});
	lib.roomParticipants().forEach(function (participant) {
		var userId = String(participant.identity || '').split('\t')[0];
		var channel = participant.dataTrack;
		if (viewers.indexOf(userId) < 0 || userId === Q.Users.loggedInUserId()) {
			return;
		}
		// only the channels that are open: asking the library to send to a closed one sends to everybody
		if (channel && channel.readyState === 'open') {
			channel.send(message);
		}
	});
};

/**
 * Listen for the live numbers of the others, which come to the people who run the event
 * @method listen
 */
Session.prototype.listen = function () {
	var o = this.options;
	var conference = o.conference && o.conference();
	var lib = conference && conference.getWebrtcSignalingLib && conference.getWebrtcSignalingLib();
	if (!lib) {
		return;
	}
	lib.event.on('presence', function (e) {
		var userId = String(e.participant && e.participant.identity || '').split('\t')[0];
		var message = Q.extend({userId: userId, at: Date.now()}, e.content);
		Presence.onLive.handle(message);
		o.onLive && o.onLive(message);
	});
};

/**
 * Tell the server what was measured since the last beat
 * @method beat
 * @param {Function} [callback]
 */
Session.prototype.beat = function (callback) {
	var self = this;
	var o = this.options;
	var sent = this.acc;
	this.zero();
	var best = this.best;
	var sample = Q.extend({}, sent, {streak: this.run, best: best});
	this.best = this.run;
	Q.req('Calendars/presence', ['presence'], function (err, response) {
		var status = !err && response && response.slots && response.slots.presence;
		if (!status) {
			// not counted: the server caps by the time since the beat it did get, so nothing is lost by sending it again
			['covered', 'face', 'attention', 'match'].forEach(function (k) {
				self.acc[k] += sent[k];
			});
			self.best = Math.max(self.best, best);
		} else {
			self.status = status;
			o.onBeat && o.onBeat(status);
		}
		callback && callback(status);
	}, {method: 'post', fields: {
		publisherId: o.publisherId,
		eventId: o.eventId,
		action: 'beat',
		sample: JSON.stringify(sample)
	}});
};

/**
 * Stop, and tell the server the person left
 * @method stop
 */
Session.prototype.stop = function () {
	var o = this.options;
	if (!this.running) {
		return;
	}
	this.running = false;
	clearInterval(this.tickTimer);
	clearInterval(this.beatTimer);
	window.removeEventListener('pagehide', this.onHide);
	this.source && this.source.stop();
	Q.req('Calendars/presence', ['presence'], function () {}, {method: 'post', fields: {
		publisherId: o.publisherId, eventId: o.eventId, action: 'left'
	}});
};

})(Q, Q.jQuery, window);
