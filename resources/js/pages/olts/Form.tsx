import { useForm } from '@inertiajs/react';
import { DeleteButton, PostButton } from '@/components/confirm';
import { Check, ErrorSummary, Field, Panel, Select } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { useCan } from '@/lib/auth';
import { bind, bindCheck } from '@/lib/form';

type Values = {
    name: string; model: string; host: string; enabled: boolean; snmp_version: string; snmp_port: string; snmp_community: string; snmp_write_community: string;
    v3_user: string; v3_context: string; v3_auth_protocol: string; v3_auth_password: string; v3_priv_protocol: string; v3_priv_password: string;
    telnet_port: string; telnet_user: string; telnet_password: string; manage_enabled: boolean; rx_warning: string; rx_critical: string; min_rx_authorize: string; auto_preset_id: string; max_onus_per_pon: string; follow_block: boolean; follow_name: boolean;
};
type Saved = Record<'snmp_community' | 'snmp_write_community' | 'v3_auth_password' | 'v3_priv_password' | 'telnet_user' | 'telnet_password', boolean>;

export default function OltForm({ id, models, presets, authOptions, privOptions, values, saved }: { id: number | null; models: Record<string, string>; presets: { value: string; label: string }[]; authOptions: Record<string, string>; privOptions: Record<string, string>; values: Values; saved: Saved }) {
    const can = useCan();
    const form = useForm<Values>(values);
    // A saved secret is never sent back: its field shows that one is kept, and stays empty to keep it.
    const secret = (key: keyof Saved) => ({ autoComplete: 'new-password', placeholder: saved[key] ? 'Saved' : undefined, required: !saved[key], ...bind(form, key) });
    const clearSecrets = () => form.setData((data) => ({ ...data, snmp_community: '', snmp_write_community: '', v3_auth_password: '', v3_priv_password: '', telnet_user: '', telnet_password: '' }));
    return (
        <AppLayout
            title={id ? 'Edit OLT' : 'New OLT'}
            actions={id ? (
                <>
                    <PostButton action={`/olts/${id}/test`} label="Test connection" className="button" />
                    {can('danger.delete') && (
                        <DeleteButton action={`/olts/${id}/delete`} label="Remove OLT" title={`Remove ${values.name}?`} message="Its ONU list and client links are removed from the portal. Nothing changes on the OLT." typeToConfirm={values.name} />
                    )}
                </>
            ) : undefined}
        >
            <ErrorSummary errors={form.errors} />
            <form onSubmit={(event) => { event.preventDefault(); form.post(id ? `/olts/${id}/save` : '/olts/save', { preserveScroll: true, onFinish: clearSecrets }); }}>
                <Panel title="OLT settings">
                    <div className="form-grid">
                        <Field label="Name" required autoComplete="off" {...bind(form, 'name')} />
                        <Select label="Model" options={models} {...bind(form, 'model')} />
                        <Field label="OLT IP" required autoComplete="off" inputMode="decimal" {...bind(form, 'host')} />

                        <h3 className="form-section-title">Telnet</h3>
                        <Field label="TCP port" type="number" min={1} max={65535} required {...bind(form, 'telnet_port')} />
                        <Field label="Username" {...secret('telnet_user')} autoComplete="off" />
                        <Field label="Password" type="password" {...secret('telnet_password')} />

                        <h3 className="form-section-title">SNMP</h3>
                        {form.data.snmp_version === '3' ? (
                            <>
                                <Field label="User" autoComplete="off" maxLength={32} required {...bind(form, 'v3_user')} />
                                <Field label="Context" autoComplete="off" maxLength={64} {...bind(form, 'v3_context')} />
                                <Select label="Authentication" options={authOptions} {...bind(form, 'v3_auth_protocol')} />
                                <Field label="Authentication password" type="password" {...secret('v3_auth_password')} required={false} />
                                <Select label="Privacy" options={privOptions} {...bind(form, 'v3_priv_protocol')} />
                                <Field label="Privacy password" type="password" {...secret('v3_priv_password')} required={false} />
                            </>
                        ) : (
                            <>
                                <Field label="Read-only community" type="password" {...secret('snmp_community')} />
                                <Field label="Read-write community" type="password" {...secret('snmp_write_community')} />
                            </>
                        )}
                        <Field label="UDP port" type="number" min={1} max={65535} required {...bind(form, 'snmp_port')} />
                        <Select label="Version" options={{ '2c': 'v2c', '3': 'v3', '1': 'v1' }} {...bind(form, 'snmp_version')} />

                        <h3 className="form-section-title">Signal and ports</h3>
                        <Field label="Signal warning (dBm)" type="number" step="0.5" min={-40} max={-8} {...bind(form, 'rx_warning')} />
                        <Field label="Signal critical (dBm)" type="number" step="0.5" min={-40} max={-8} {...bind(form, 'rx_critical')} />
                        <Field label="Reject new ONUs below (dBm)" type="number" step="0.5" min={-40} max={-8} placeholder="No limit" {...bind(form, 'min_rx_authorize')} />
                        {presets.length > 0 && <Select label="Add new ONUs automatically" placeholder="Off" options={presets} {...bind(form, 'auto_preset_id')} />}
                        <Field label="Max ONUs per PON port" type="number" min={1} max={128} {...bind(form, 'max_onus_per_pon')} />

                        <div className="span2 olt-form-switches">
                            <Check label="Read this OLT" {...bindCheck(form, 'enabled')} />
                            <Check label="Allow changes from the portal" {...bindCheck(form, 'manage_enabled')} />
                            <Check label="Turn off the ONU of a blocked client" {...bindCheck(form, 'follow_block')} />
                            <Check label="Name the ONU after its client" {...bindCheck(form, 'follow_name')} />
                        </div>
                        <div className="span2 form-actions"><button className="primary" disabled={form.processing}>Save OLT</button></div>
                    </div>
                </Panel>
            </form>
        </AppLayout>
    );
}
