-- Adding new ONUs by themselves with one of the OLT's presets (off unless a preset is chosen for it), and when the OLT
-- last sent an SNMP trap to the portal's trap receiver.
ALTER TABLE olts
  ADD COLUMN IF NOT EXISTS auto_preset_id INT UNSIGNED NULL AFTER min_rx_authorize,
  ADD COLUMN IF NOT EXISTS last_trap_at DATETIME NULL AFTER auto_preset_id;
