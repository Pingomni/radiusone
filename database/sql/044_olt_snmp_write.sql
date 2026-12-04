-- OLT changes over SNMP (restart, turn off, rename an ONU; autofind and a PON port off or on). An OLT saved before
-- this has no write community: it keeps changing over telnet until it is saved again with one, which the form now
-- requires (as it does telnet). With SNMP v3 the OLT's own user writes.
ALTER TABLE olts
  ADD COLUMN IF NOT EXISTS snmp_write_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER snmp_community,
  ADD COLUMN IF NOT EXISTS snmp_write_community VARCHAR(255) NULL AFTER snmp_write_enabled;
