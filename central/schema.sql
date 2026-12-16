-- R12 central trigger: one row per registered installation (operational data only).
-- On connect.code.hr this table lives beside the license table; the reference keeps its own copy.
CREATE TABLE IF NOT EXISTS wake_sites (
	install_id CHAR(32) NOT NULL,
	license_id BIGINT UNSIGNED NOT NULL,
	host VARCHAR(190) NOT NULL,
	path VARCHAR(100) NOT NULL DEFAULT '',
	route VARCHAR(8) NOT NULL DEFAULT 'pretty',
	plugin VARCHAR(20) NOT NULL DEFAULT '',
	ref CHAR(64) NOT NULL,
	state VARCHAR(12) NOT NULL DEFAULT 'verify',
	next_at INT UNSIGNED NOT NULL DEFAULT 0,
	wake_at INT UNSIGNED NOT NULL DEFAULT 0,
	beat_at INT UNSIGNED NOT NULL DEFAULT 0,
	active_at INT UNSIGNED NOT NULL DEFAULT 0,
	success_at INT UNSIGNED NOT NULL DEFAULT 0,
	woken_at INT UNSIGNED NOT NULL DEFAULT 0,
	ran SMALLINT UNSIGNED NOT NULL DEFAULT 0,
	late INT UNSIGNED NOT NULL DEFAULT 0,
	error VARCHAR(16) NOT NULL DEFAULT '',
	self_runs TINYINT UNSIGNED NOT NULL DEFAULT 0,
	fails SMALLINT UNSIGNED NOT NULL DEFAULT 0,
	ok_at INT UNSIGNED NOT NULL DEFAULT 0,
	last_code SMALLINT UNSIGNED NOT NULL DEFAULT 0,
	last_wake INT UNSIGNED NOT NULL DEFAULT 0,
	lease_until INT UNSIGNED NOT NULL DEFAULT 0,
	claim CHAR(16) NULL,
	verified_at INT UNSIGNED NOT NULL DEFAULT 0,
	created_at INT UNSIGNED NOT NULL DEFAULT 0,
	PRIMARY KEY (install_id),
	UNIQUE KEY host (host),
	KEY due (wake_at),
	KEY claim (claim)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin;

-- Reference only (tests): on connect.code.hr the existing license table answers.
CREATE TABLE IF NOT EXISTS licenses (
	id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	license_key VARCHAR(23) NOT NULL,
	site_host VARCHAR(190) NOT NULL,
	active TINYINT(1) NOT NULL DEFAULT 1,
	PRIMARY KEY (id),
	KEY site_host (site_host)
) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin;
