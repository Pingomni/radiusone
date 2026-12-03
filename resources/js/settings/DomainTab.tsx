import { router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { useConfirm } from '@/components/confirm';
import { SettingsRows, Sheet } from '@/components/settings';
import { Field, FormActions, Select, State, TextArea } from '@/components/ui';
import type { PortalDomain } from '@/settings/types';

const METHODS = { letsencrypt: "Let's Encrypt (free, renews by itself)", own: 'My own certificate' };

/** Settings → Address & SSL. A root helper does the work (ops/radiusone-portal-domain); this page asks for it and follows it. */
export function DomainTab({ d }: { d: PortalDomain }) {
    const ask = useConfirm();
    const form = useForm({ host: d.host, method: 'letsencrypt', redirect: true, certificate: '', key: '' });
    const [live, setLive] = useState(d.status);
    useEffect(() => setLive(d.status), [d.status]);
    const running = live.state === 'running';
    useEffect(() => {
        if (!running) return;
        const timer = window.setInterval(async () => {
            try {
                const response = await fetch('/settings/domain/status', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
                if (!response.ok) return;
                const next = (await response.json()) as PortalDomain['status'];
                setLive(next);
                if (next.state !== 'running') {
                    window.clearInterval(timer);
                    // On another address this page may already lead there; the link below opens it.
                    if (!next.host || next.host === window.location.hostname) router.reload();
                }
            } catch {
                // nginx reloads, or this address already leads to the new one: the link below opens it.
            }
        }, 2000);
        return () => window.clearInterval(timer);
    }, [running]);

    const host = form.data.host.trim().toLowerCase();
    const moves = host !== d.host;
    const cert = d.certificate;
    const asked = live.host || host;
    return (
        <>
            <Sheet title="Address & SSL" meta={running ? <State tone="warning">changing…</State> : undefined}>
                <SettingsRows
                    rows={[
                        ['Portal address', `https://${d.host}`],
                        ['Certificate from', cert ? cert.issuer || 'Unknown' : 'Could not be read'],
                        ...(cert ? [
                            ['Valid until', <State key="until" tone={cert.days < 0 ? 'danger' : cert.days < 15 ? 'warning' : 'success'}>{cert.days < 0 ? `expired ${cert.expires}` : `${cert.expires} (${cert.days} days)`}</State>] as [string, React.ReactNode],
                            ['Matches the address', cert.covers ? 'Yes' : <State key="covers" tone="danger">No</State>] as [string, React.ReactNode],
                        ] : []),
                    ]}
                />
                {live.message && <p role="status" className={`panel-text ${live.state === 'failed' ? 'danger-text' : live.state === 'done' ? 'success-text' : ''}`.trim()}>{live.message}</p>}
                {running && asked && asked !== window.location.hostname && (
                    <p className="panel-text">If this page stops answering, open <a href={`https://${asked}/settings?tab=domain`}>https://{asked}</a> and sign in again.</p>
                )}
                {live.state === 'done' && live.host && live.host !== window.location.hostname && (
                    <p className="panel-text"><a className="button primary" href={`https://${live.host}/settings?tab=domain`}>Open https://{live.host}</a></p>
                )}
            </Sheet>
            <Sheet title="Change">
                {d.problem ? <p className="hint panel-text">{d.problem}</p> : (
                    <form
                        className="form-grid"
                        onSubmit={async (event) => {
                            event.preventDefault();
                            const ok = await ask({
                                title: moves ? `Move the portal to ${host}?` : `Change the certificate of ${host}?`,
                                message: moves
                                    ? 'Everyone signs in again on the new address. If the certificate or the new address does not work, the current one stays. RADIUS is not affected.'
                                    : 'If the new certificate does not work, the current one stays. RADIUS is not affected.',
                                confirmLabel: moves ? 'Move the portal' : 'Change certificate',
                                typeToConfirm: moves ? host : undefined,
                            });
                            if (ok) form.post('/settings/domain', { preserveScroll: true, onSuccess: () => form.reset('certificate', 'key') });
                        }}
                    >
                        <Field
                            label="Address"
                            name="host"
                            required
                            spellCheck={false}
                            autoCapitalize="off"
                            placeholder="radius.example.com"
                            hint="Point its DNS record at this server first."
                            value={form.data.host}
                            onChange={(e) => form.setData('host', e.target.value)}
                        />
                        <Select
                            label="Certificate"
                            name="method"
                            options={METHODS}
                            hint={form.data.method === 'letsencrypt' ? 'Port 80 must be open from the internet.' : undefined}
                            value={form.data.method}
                            onChange={(e) => form.setData('method', e.target.value)}
                        />
                        {form.data.method === 'own' && (
                            <>
                                <TextArea
                                    label="Certificate (PEM)"
                                    name="certificate"
                                    required
                                    rows={6}
                                    spellCheck={false}
                                    hint="The server certificate first, then the intermediate ones. You renew it here yourself."
                                    value={form.data.certificate}
                                    onChange={(e) => form.setData('certificate', e.target.value)}
                                />
                                <TextArea
                                    label="Private key (PEM)"
                                    name="key"
                                    required
                                    rows={6}
                                    spellCheck={false}
                                    autoComplete="off"
                                    hint="Without a passphrase. It is never shown again."
                                    value={form.data.key}
                                    onChange={(e) => form.setData('key', e.target.value)}
                                />
                            </>
                        )}
                        {moves && (
                            <label className="span2 check">
                                <input type="checkbox" name="redirect" checked={form.data.redirect} onChange={(e) => form.setData('redirect', e.target.checked)} />
                                {' '}Keep {d.host} working: it leads to the new address (keep its DNS record)
                            </label>
                        )}
                        <FormActions>
                            <button className="primary" disabled={form.processing || running}>{moves ? 'Move the portal' : 'Change certificate'}</button>
                        </FormActions>
                    </form>
                )}
            </Sheet>
        </>
    );
}
