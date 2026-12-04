-- An ONU that follows its client, per OLT and off unless turned on under Edit:
-- follow_block turns the ONU off while its client gets no service (disabled, suspended, archived, or expired with no
-- restricted plan) and on again when it does; follow_name keeps the ONU's name on the OLT the same as the client's.
-- olt_onu_follow is what the portal itself did to an ONU, so it only undoes its own work: off_by "portal" is an ONU the
-- portal turned off (the only kind it turns on again), "kept" is one an operator turned back on by hand while the client
-- was still blocked (left alone until the client has service again). name_form and name_seen are the name the portal
-- last saw matching the client ("full": name and username, "user": username only): a name changed by hand stops following.
ALTER TABLE olts
  ADD COLUMN IF NOT EXISTS follow_block TINYINT(1) NOT NULL DEFAULT 0 AFTER auto_preset_id,
  ADD COLUMN IF NOT EXISTS follow_name TINYINT(1) NOT NULL DEFAULT 0 AFTER follow_block;

CREATE TABLE IF NOT EXISTS olt_onu_follow (
  olt_id INT UNSIGNED NOT NULL,
  sn VARCHAR(32) NOT NULL,
  off_by VARCHAR(8) NULL,
  name_form VARCHAR(8) NULL,
  name_seen VARCHAR(64) NULL,
  tried_at DATETIME NULL,
  error VARCHAR(255) NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (olt_id, sn),
  CONSTRAINT fk_olt_onu_follow_olt FOREIGN KEY (olt_id) REFERENCES olts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
