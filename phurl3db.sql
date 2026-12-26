--
-- Database: `phurl3`
--
--
-- Dump from 11:07 18/10/2012 by Martyn Watton
--

-- --------------------------------------------------------

--
-- Table structure for table `phurl_api`
--

CREATE TABLE IF NOT EXISTS `phurl_api` (
  `apiKey` varchar(32) NOT NULL,
  `time` int(11) NOT NULL,
  `remain` int(11) NOT NULL,
  PRIMARY KEY (apiKey)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `phurl_options`
--

CREATE TABLE IF NOT EXISTS `phurl_options` (
  `option` varchar(64) NOT NULL,
  `value` text NOT NULL,
  PRIMARY KEY (`option`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Dumping data for table `phurl_options`
--

INSERT INTO `phurl_options` (`option`, `value`) VALUES
('shortcode_type', 'r'),
('site_url', ''),
('site_title', 'Phurl-ng'),
('site_slogan', 'URLs made shorter, URLs made simpler.'),
('theme_path', 'includes/themes/phurl-ng/'),
('api_limit', '250'),
('pr_email', ''),
('user_sett', '00');

-- --------------------------------------------------------

--
-- Table structure for table `phurl_passReset`
--

CREATE TABLE IF NOT EXISTS `phurl_passReset` (
  `uId` int(11) NOT NULL,
  `temp_pass` varchar(255) NOT NULL,
  `create_time` datetime NOT NULL,
  `ip` text NOT NULL,
  `hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (uId),
  UNIQUE KEY (hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- --------------------------------------------------------

--
-- Table structure for table `phurl_session`
--

CREATE TABLE IF NOT EXISTS `phurl_session` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `session` varchar(64) NOT NULL,
  `uId` int(11) NOT NULL,
  `ip` varchar(45) NOT NULL,
  `time` int(32) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY (`session`),
  KEY (`uId`),
  KEY (`time`)
) ENGINE=InnoDB  DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1 ;

-- --------------------------------------------------------

--
-- Table structure for table `phurl_settings`
--

CREATE TABLE IF NOT EXISTS `phurl_settings` (
  `last_number` bigint(20) unsigned NOT NULL DEFAULT '0',
  KEY `last_number` (`last_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Dumping data for table `phurl_settings`
--

INSERT INTO `phurl_settings` (`last_number`) VALUES
(1);

-- --------------------------------------------------------

--
-- Table structure for table `phurl_stats`
--

CREATE TABLE IF NOT EXISTS `phurl_stats` (
  `alias` varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `country` varchar(32) NOT NULL,
  `clicks` bigint unsigned NOT NULL,
  PRIMARY KEY (alias,country)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

--
-- Dumping data for table `phurl_stats`
--

-- --------------------------------------------------------

--
-- Table structure for table `phurl_urls`
--

CREATE TABLE IF NOT EXISTS `phurl_urls` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `url` text CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `code` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `alias` varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `date_added` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expire_date` datetime DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `ip` text NOT NULL,
  `api` varchar(32) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`),
  KEY `alias` (`alias`)
) ENGINE=InnoDB  DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=2 ;

--
-- Dumping data for table `phurl_urls`
--

-- --------------------------------------------------------

--
-- Table structure for table `phurl_users`
--

CREATE TABLE IF NOT EXISTS `phurl_users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `uname` varchar(45) NOT NULL,
  `fname` varchar(45) NOT NULL,
  `lname` varchar(45) NOT NULL,
  `email` varchar(45) NOT NULL,
  `password` varchar(255) NOT NULL,
  `apiKey` varchar(32) NOT NULL,
  `api_token_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `type` enum('n','a') NOT NULL DEFAULT 'n',
  `suspended` enum('0','1') NOT NULL DEFAULT '0',
  `salt` varchar(16) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY (uname),
  UNIQUE KEY (email),
  UNIQUE KEY (apiKey),
  UNIQUE KEY (api_token_hash)
) ENGINE=InnoDB  DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1 ;

--
-- Dumping data for table `phurl_users`
--


-- Bounded security rate-limit counters, without raw request identities.
CREATE TABLE IF NOT EXISTS phurl_auth_attempts (
  bucket char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  expires int unsigned NOT NULL,
  attempts int unsigned NOT NULL,
  KEY (expires)
) ENGINE=InnoDB;

-- Phurl-ng forward migration baseline, version independent of application VERSION.
CREATE TABLE IF NOT EXISTS phurl_schema_migrations (
  version smallint unsigned NOT NULL PRIMARY KEY,
  name varchar(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  applied_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO phurl_schema_migrations (version, name) VALUES (1, 'baseline-phurl-ng');

-- Append-only administrator moderation history; application records remain unchanged.
CREATE TABLE phurl_link_moderation (
  event_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  link_id int unsigned NOT NULL,
  actor_id int NOT NULL,
  action enum('quarantine','reactivate') NOT NULL,
  reason varchar(500) NOT NULL,
  occurred_at datetime NOT NULL,
  KEY link_events (link_id,event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO phurl_schema_migrations (version, name) VALUES (2, 'link-moderation-events');

-- Bounded public reports; reporter contact and IP are never stored here.
CREATE TABLE phurl_abuse_reports (
  report_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  link_id int unsigned NOT NULL,
  category enum('phishing','malware','spam','illegal','other') NOT NULL,
  details varchar(500) NOT NULL,
  created_at datetime NOT NULL,
  status enum('pending','reviewed','resolved') NOT NULL DEFAULT 'pending',
  reviewed_by int NULL,
  reviewed_at datetime NULL,
  review_reason varchar(500) NULL,
  resolved_by int NULL,
  resolved_at datetime NULL,
  resolve_reason varchar(500) NULL,
  KEY report_queue (status,report_id),
  KEY report_link (link_id,report_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO phurl_schema_migrations (version,name) VALUES (3,'abuse-report-queue');
