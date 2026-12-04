import { Link, router } from '@inertiajs/react';
import { useCallback, useEffect, useState } from 'react';
import { PostButton } from '@/components/confirm';
import { Empty, Panel, Status, Time, State } from '@/components/ui';
import { useCan } from '@/lib/auth';
import { onuName, OnuStatus, SignalReading, type OnuRow } from '@/components/olt';

export type ClientOnuData = {
    link: { sn: string; olt: string; oltId: number; source: string; evidence: string; linkedAt: string } | null;
    onu: OnuRow | null;
    found: { mac: string; onus: { sn: string; position: string }[] } | null;
    hasOlts: boolean;
    addOn: { id: number; name: string }[];
    /** What may be done to the ONU from here. */
    manage: { quick: boolean; read: boolean; remove: boolean; offByPortal: boolean };
};

type Lan = { port: number; speed: string; up: boolean; on: boolean | null };
type Ports = { ok: true; data: { lan: Lan[] }; age?: number } | { ok: false; error: string };

/** The ONU's LAN ports, asked from the OLT when the tab opens: what is plugged in, and a port turned off or on. */
function LanPorts({ base, mayChange }: { base: string; mayChange: boolean }) {
    const [ports, setPorts] = useState<Ports | null>(null);
    const [busy, setBusy] = useState(false);
    const read = useCallback(async (fresh: boolean) => {
        setBusy(true);
        try {
            const response = await fetch(`${base}/live?${fresh ? 'fresh' : 'quick'}=1`, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error(String(response.status));
            const answer = (await response.json()) as Ports;
            setPorts(answer);
            // The tab opens with the last read at once; if that is not from just now, the OLT is asked straight after.
            if (!fresh && answer.ok && (answer.age ?? 0) > 30) {
                const again = await fetch(`${base}/live?fresh=1`, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
                if (again.ok) {
                    const next = (await again.json()) as Ports;
                    if (next.ok) setPorts(next);
                }
            }
        } catch {
            setPorts({ ok: false, error: 'The portal could not be reached, or your session ended. Reload the page and try again.' });
        } finally {
            setBusy(false);
        }
    }, [base]);
    useEffect(() => { void read(false); }, [read]);
    return (
        <Panel title="LAN ports" actions={<button type="button" className="button" disabled={busy} onClick={() => void read(true)}>{busy ? 'Reading…' : 'Read again'}</button>}>
            {ports === null && <p className="hint">Asking the OLT…</p>}
            {ports && !ports.ok && <p className="field-error" role="alert">{ports.error}</p>}
            {ports?.ok && ports.data.lan.length === 0 && <p className="hint">The ONU did not report its LAN ports. It may be offline.</p>}
            {ports?.ok && ports.data.lan.map((p) => (
                <div className="kv" key={p.port}>
                    <span>LAN {p.port}</span>
                    <span className="lan-port-state">
                        {p.on === false ? <Status tone="warning">Turned off</Status> : <Status tone={p.up ? 'good' : 'neutral'}>{p.up ? `Up${p.speed ? `, ${p.speed} Mbit/s` : ''}` : 'Nothing plugged in'}</Status>}
                        {mayChange && p.on !== null && (p.on
                            ? <PostButton action={`${base}/lan/${p.port}`} data={{ state: 'off' }} preserveState onSuccess={() => void read(true)} label="Turn off" confirm={{ title: `Turn LAN port ${p.port} off?`, message: 'Whatever is plugged into this port on the ONU loses its connection.', confirmLabel: 'Turn off' }} />
                            : <PostButton action={`${base}/lan/${p.port}`} data={{ state: 'on' }} preserveState onSuccess={() => void read(true)} label="Turn on" className="link" />)}
                    </span>
                </div>
            ))}
        </Panel>
    );
}

const Row = ({ label, children }: { label: string; children: React.ReactNode }) => (
    <div className="kv"><span>{label}</span><strong>{children}</strong></div>
);

/** The client's ONU. The buttons are not a form because this tab sits inside the client's form. */
export default function ClientOnu({ username, data, canLink, archived = false }: { username: string; data: ClientOnuData; canLink: boolean; archived?: boolean }) {
    const [sn, setSn] = useState('');
    const base = `/clients/${encodeURIComponent(username)}/onu`;
    const link = (serial: string) => router.post(base, { sn: serial }, { preserveScroll: true, onSuccess: () => setSn('') });
    const { link: current, onu, found, manage } = data;
    const onuBase = current && onu ? `/olts/${current.oltId}/onus/${onu.id}` : '';
    const differs = current && found && !found.onus.some((o) => o.sn === current.sn);
    const can = useCan();
    const addOn = can('nas.manage') && canLink ? data.addOn : [];

    if (!data.hasOlts) return <Empty>No OLT has been added yet. Add one under <Link href="/olts">OLT</Link>.</Empty>;
    return (
        <>
            <Panel title="ONU" actions={current && canLink ? <PostButton action={`${base}/unlink`} label="Unlink" confirm={{ title: 'Unlink this ONU?', message: 'Only the link in the portal is removed. Nothing changes on the OLT.' }} /> : undefined}>
                {current ? (
                    <>
                        {onu ? (
                            <>
                                {archived && <p className="field-error" role="status">This client is archived, and its ONU is still on the OLT.</p>}
                                <Row label="Status">{onu.active === false ? <State tone="warning">{manage.offByPortal ? 'Turned off: the client has no service' : 'Turned off'}</State> : <OnuStatus status={onu.status} />}</Row>
                                <Row label="Signal at the ONU, dBm"><SignalReading dbm={onu.rx} oltDbm={onu.oltRx} /></Row>
                                <Row label="OLT and port"><Link href={`/olts/${current.oltId}?q=${encodeURIComponent(current.sn)}`}>{current.olt}</Link> <span className="mono">{onu.position}</span></Row>
                                <Row label="Serial number"><span className="mono">{onu.sn}</span></Row>
                                <Row label="Name on the OLT">{onuName(onu.description).name || '-'}</Row>
                                {onuName(onu.description).note && <Row label="Address or comment">{onuName(onu.description).note}</Row>}
                                <Row label="Model">{onu.model || '-'}</Row>
                                <Row label="Line profile">{onu.profile || '-'}</Row>
                                <Row label="Distance">{onu.distance === null ? '-' : `${onu.distance} m`}</Row>
                                <Row label="Last came online"><Time value={onu.lastUp} /></Row>
                                <Row label="Last went offline"><Time value={onu.lastDown} /></Row>
                                <Row label="Reason it last went offline">{onu.downCause || '-'}</Row>
                                <Row label="Read from the OLT"><Time value={onu.seen} /></Row>
                                <div className="form-actions">
                                    {manage.quick && !archived && onu.active !== false && onu.status === 'online' && (
                                        <PostButton action={`${onuBase}/reboot`} label="Restart" className="button" preserveState confirm={{ title: `Restart ONU ${onu.sn}?`, message: 'The customer is offline for a minute or two.', confirmLabel: 'Restart' }} />
                                    )}
                                    {manage.quick && !archived && onu.active !== false && (
                                        <PostButton action={`${onuBase}/disable`} label="Turn off" className="button" preserveState confirm={{ title: `Turn ONU ${onu.sn} off?`, message: 'The customer has no service until it is turned on again. Its settings stay on the OLT.', confirmLabel: 'Turn off' }} />
                                    )}
                                    {manage.quick && !archived && onu.active === false && <PostButton action={`${onuBase}/enable`} label="Turn on" className="button primary" preserveState />}
                                    {manage.remove && archived && (
                                        <PostButton action={`${onuBase}/delete`} data={{ stay: 1 }} label="Remove from the OLT" className="button danger" confirm={{ title: `Remove ${onu.sn} from the OLT?`, message: 'The ONU and its service ports are deleted on the OLT. Do this when the device has been collected.', confirmLabel: 'Remove', typeToConfirm: onu.sn }} />
                                    )}
                                    <Link className="button" href={onuBase}>Live details</Link>
                                </div>
                            </>
                        ) : (
                            <>
                                <p className="field-error" role="status">The linked ONU {current.sn} is not on {current.olt} any more. It may have been removed or replaced.</p>
                            </>
                        )}
                        <Row label="How it was linked">{current.source}{current.evidence ? `: ${current.evidence}` : ''}</Row>
                    </>
                ) : <p className="hint">No ONU yet. It is linked by itself once the client is online.</p>}
            </Panel>
            {onuBase !== '' && manage.read && !archived && <LanPorts base={onuBase} mayChange={manage.quick} />}
            {found && (!current || differs) && (
                <Panel title={differs ? 'The session points to a different ONU' : 'Found from the session'}>
                    <p className="hint">The OLT sees this client&apos;s MAC {found.mac} behind:</p>
                    {found.onus.map((o) => (
                        <div className="kv" key={o.sn}>
                            <span className="mono">{o.sn} ({o.position})</span>
                            {canLink && <button type="button" className="button" onClick={() => link(o.sn)}>Link this ONU</button>}
                        </div>
                    ))}
                </Panel>
            )}
            {addOn.length > 0 && (!current || !onu) && (
                <Panel title="Add a new ONU for this client">
                    <p className="hint">Plug the ONU in at the customer, then look for it on the OLT. Once added, it is linked to this client.</p>
                    <div className="form-actions">
                        {addOn.map((o) => <Link key={o.id} className="button" href={`/olts/${o.id}/provision?client=${encodeURIComponent(username)}`}>Look on {o.name}</Link>)}
                    </div>
                </Panel>
            )}
            {canLink && (
                <Panel title={current ? 'Link a different ONU' : 'Link by serial number'}>
                    <label>
                        <span>ONU serial number</span>
                        <input
                            className="mono"
                            value={sn}
                            autoComplete="off"
                            spellCheck={false}
                            placeholder="HWTC1234ABCD"
                            onChange={(e) => setSn(e.target.value)}
                            onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); link(sn); } }}
                        />
                    </label>
                    <div className="form-actions"><button type="button" className="button primary" disabled={!sn.trim()} onClick={() => link(sn)}>Link ONU</button></div>
                </Panel>
            )}
        </>
    );
}
