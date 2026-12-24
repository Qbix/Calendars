CREATE TABLE IF NOT EXISTS {{prefix}}event (
  publisherId VARCHAR(31) /*!40100 CHARACTER SET binary*/ NOT NULL,
  streamName VARCHAR(255) /*!40100 CHARACTER SET binary*/ NOT NULL,
  interests VARCHAR(2046) NULL /*!40100 COMMENT 'json encoded event interests'*/,
  location VARCHAR(1023) NULL /*!40100 COMMENT 'json encoded event location'*/,
  PRIMARY KEY (publisherId, streamName)
) /*!40100 ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='stored additional info for Calendars/event'*/;
