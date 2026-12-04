import { Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { PostButton } from '@/components/confirm';
import { Panel, Status, Time, type StatusTone } from '@/components/ui';

export type LineData = {
    verdict: { tone: StatusTone; title: string; text: string };
    checks: { label: string; tone: StatusTone; text: string }[];
    onu: { oltId: number; id: number; sn: string; olt: string; position: string; online: boolean; active: boolean; canChange: boolean; offByPortal: boolean } | null;
    session: boolean;
    asked: boolean;
    error: string | null;
    canAsk: boolean;
    seen: string | null;
};

/**
 * Check line: why this customer has, or has not, internet. It opens with what the portal already knows; Check now
 * asks the OLT about the client's ONU. The buttons are not a form because this sits inside the client's form.
 */
export default function LineCheck({ username, initial }: { username: string; initial: LineData }) {
    const [line, setLine] = useState(initial);
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);
    // An action reloads the page's data: the answer follows it.
    useEffect(() => setLine(initial), [initial]);
    const check = async () => {
        setBusy(true);
        setFailed(false);
        try {
            const response = await fetch(`/clients/${encodeURIComponent(username)}/line${line.canAsk ? '?live=1' : ''}`, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error(String(response.status));
            setLine((await response.json()) as LineData);
        } catch {
            setFailed(true);
        } finally {
            setBusy(false);
        }
    };
    const { verdict, onu } = line;
    const base = onu ? `/olts/${onu.oltId}/onus/${onu.id}` : '';
    return (
        <Panel title="Line" className="line-check" actions={<button type="button" className="button primary" disabled={busy} onClick={() => void check()}>{busy ? 'Checking…' : 'Check now'}</button>}>
            <div className={`line-verdict is-${verdict.tone}`} role="status" aria-live="polite">
                <strong>{verdict.title}</strong>
                <p>{verdict.text}</p>
            </div>
            {failed && <p className="field-error" role="alert">The check did not finish. Reload the page and try again.</p>}
            {line.error && <p className="field-error" role="alert">The OLT could not be asked: {line.error}</p>}
            <div className="line-checks">
                {line.checks.map((c) => (
                    <div className="kv" key={c.label}><span>{c.label}</span><Status tone={c.tone}>{c.text}</Status></div>
                ))}
            </div>
            {onu && (
                <div className="form-actions line-actions">
                    {onu.canChange && onu.active && onu.online && (
                        <PostButton action={`${base}/reboot`} label="Restart ONU" className="button" preserveState confirm={{ title: `Restart ONU ${onu.sn}?`, message: 'The customer is offline for a minute or two.', confirmLabel: 'Restart' }} />
                    )}
                    {onu.canChange && onu.active && (
                        <PostButton action={`${base}/disable`} label="Turn off ONU" className="button" preserveState confirm={{ title: `Turn ONU ${onu.sn} off?`, message: 'The customer has no service until it is turned on again. Its settings stay on the OLT.', confirmLabel: 'Turn off' }} />
                    )}
                    {onu.canChange && !onu.active && <PostButton action={`${base}/enable`} label="Turn on ONU" className="button primary" preserveState />}
                    <Link className="button" href={base}>Open ONU</Link>
                    <span className="hint line-source">{line.asked ? 'The OLT was asked just now.' : line.seen ? <>From the OLT&apos;s read at <Time value={line.seen} /></> : null}</span>
                </div>
            )}
        </Panel>
    );
}
