import { type TagData } from '@/components/ui';

export type Overview = { engine: TagData; rows: [string, string][] };

export type UpdateStatus = { state: string; step: string; message: string; from: string; to: string; at: string };
export type SoftwareUpdate = {
    current: string;
    ready: boolean;
    running: boolean;
    check: { at: string; current: string; latest: string; newer: boolean; tag: string; notes: string; url: string; published: string; problem: string } | null;
    status: UpdateStatus | null;
    log: string[];
    /** The server still uses the layout from before 2.3: offer "Finish moving to RadiusOne". */
    move: boolean;
};

export type Operator = { id: number; name: string; email: string; username: string; role: string; enabled: boolean; twoFactor: TagData; lastLogin: string; self: boolean };

export type Branding = { custom: boolean; remote: boolean; url: string; hasSetting: boolean; name: string; product: string };

export type Template = { subject: string; email_body: string; sms_body: string; email_enabled: string; sms_enabled: string };

export type Bulk = { channel: 'email' | 'sms'; q: string; rows: { id: number; username: string; recipient: string; eligibility: string }[]; more: boolean; selected: number[]; audience: string; subject: string; body: string };

export type PreviewItem = { username: string; recipient: string; reason: string; subject: string; body: string };

export type Preview = { token: string; channel: string; eligible: number; items: PreviewItem[]; sample: PreviewItem };

export type HistoryRow = { id: number; queued: string; username: string; template: string; channel: string; recipient: string; status: TagData; reason: string };

export type SmsGateway = {
    enabled: string; provider: string; country_code: string; method: string; url: string; body: string; success: string;
    twilio_sid: string; twilio_from: string; twilio_token_saved: boolean; infobip_base_url: string; infobip_from: string; infobip_api_key_saved: boolean;
};

export type EmailGateway = {
    enabled: string; provider: string; transport: string; host: string; port: string; encryption: string; username: string; from_email: string; from_name: string;
    reply_to: string; timeout: string; password_saved: boolean;
    mailgun_domain: string; mailgun_region: string; mailgun_api_key_saved: boolean;
};

export type AdminSettings = {
    enabled: boolean; emails: string; phones: string; alert_email: boolean; alert_sms: boolean; checks: string[]; report_enabled: boolean; report_time: string;
    alert_telegram: boolean; report_telegram: boolean; telegram_chats: string; telegram_token_saved: boolean; templates: Record<string, string>;
};

export type AdminEvent = { at: string; kind: TagData; text: string; sent: string };

export type Notifications = {
    view: 'templates' | 'gateways' | 'bulk' | 'preview' | 'history' | 'admin';
    admin?: { settings: AdminSettings; checks: Record<string, string>; recent: AdminEvent[]; templates: Record<string, { label: string; default: string }>; placeholders: Record<'alert' | 'report', string[]> };
    ready: { email: boolean; sms: boolean };
    gateway?: 'email' | 'sms' | null;
    providers?: Record<string, string>;
    sms?: SmsGateway;
    email?: EmailGateway;
    labels?: Record<string, string>;
    tokens?: string[];
    templates?: Record<string, Template>;
    template?: string | null;
    bulk?: Bulk | null;
    preview?: Preview | null;
    history?: { before: number; older: number | null; rows: HistoryRow[] };
};

export type BackupDestination = {
    id: string; type: 's3' | 'sftp'; name: string; enabled: boolean; keep: number; connected: boolean;
    provider?: string; endpoint?: string; region?: string; bucket?: string; prefix?: string; access_key?: string; secret_key_saved?: boolean;
    host?: string; port?: string; user?: string; path?: string; public_key?: string; fingerprint?: string;
};

export type BackupRun = {
    at: string; ok: boolean; error?: string; database?: { file: string; size: number }; documents?: { file: string; size: number };
    destinations: Record<string, { name: string; type: string; ok: boolean; message: string; removed: number }>; local_removed?: number;
};

export type Backups = {
    passphraseSet: boolean; localDays: number; localDaysOptions: Record<string, string>; destinations: BackupDestination[];
    types: Record<string, string>; keepOptions: Record<string, string>; status: BackupRun | null;
    local: { name: string; size: number; at: string }[]; localCount: number; s3Providers: Record<string, string>;
    manualReady: boolean; running: boolean;
};

export type RetentionRun = { sessions: number; logins: number; finished: boolean; at: string };

export type Retention = {
    periods: { sessions: number; logins: number };
    stats: { sessions: { rows: number; oldest: string }; logins: { rows: number; oldest: string }; lastRun: RetentionRun | null };
    options: { sessions: Record<string, string>; logins: Record<string, string> };
};

export type Documents = {
    values: Record<string, string>; defaults: Record<string, string>; labels: Record<string, string>; lines: Record<string, number>; placeholders: string[];
};

export type ContractSettings = { template: string; title: string; default: string; placeholders: string[]; max: number; licensed: boolean };

export type PaySettings = {
    values: Record<'enabled' | 'host' | 'language' | 'color' | 'title' | 'intro' | 'footer' | 'pok_enabled' | 'stripe_enabled' | 'pok_mode' | 'stripe_mode'
        | 'pok_test_merchant_id' | 'pok_test_key_id' | 'pok_live_merchant_id' | 'pok_live_key_id', string>;
    /** Which secrets are saved: pok_test, pok_live, stripe_test, stripe_live. */
    saved: Record<string, boolean>; webhookUrl: string; suggestedHost: string; languages: Record<string, string>; defaults: Record<string, { title: string; intro: string }>;
    logo: string | null; licensed: boolean;
    payments: { id: number; username: string; provider: string; status: string; amount: string; currency: string; period_end: string; created_at: string; note: string; invoice_id: number | null }[];
};

export type Regional = {
    timezone: string; timezones: Record<string, string>; timezoneLog: string[]; timezoneReady: boolean;
    currency: string; currencies: Record<string, string>; issuedOther: number;
};

/** Settings → License (SettingsController::settings, License::current). */
export type License = {
    state: 'none' | 'active' | 'expired' | 'invalid'; customer?: string; id?: string; expires?: string; error?: string;
    /** community: the free key, which registers the server and turns on no Pro feature; pro: a paid key. */
    edition?: 'community' | 'pro';
    features: Record<string, boolean>; names: Record<string, string>;
    /** Clients that count (not archived) and how many this licence allows; null: no limit. */
    clientCount: number; clientLimit: number | null; clients?: number | null;
    /** The licence's registration with the PingOmni account portal (report only: Pro never depends on it). */
    activation: { status: 'off' | 'pending' | 'registered' | 'in_use' | 'refused' | 'unreachable'; message: string; hostname: string | null; last_ok: string | null; account_url: string };
    /** Registration::status(): whether the console needs a key, and the days left before it asks for one. */
    registration: { state: 'registered' | 'grace' | 'locked'; reason: 'none' | 'invalid' | 'expired'; days_left: number | null; expires: string | null };
    /** Where the free RadiusOne Community key is issued, and renewed. */
    registerUrl: string;
};

/** Settings → Address & SSL (PortalDomainController::props). */
export type PortalDomain = {
    host: string;
    certificate: { issuer: string; expires: string; days: number; covers: boolean } | null;
    problem: string;
    status: { state: 'none' | 'running' | 'done' | 'failed'; message: string; host: string };
};

export type FirewallRule = {
    id: number;
    position: number;
    action: 'accept' | 'drop' | 'reject';
    protocol: 'tcp' | 'udp' | 'tcp+udp' | 'icmp' | 'any';
    source: string;
    ports: string;
    comment: string;
    enabled: boolean;
    created_by: string;
    expires_at: string | null;
    expired: boolean;
};

export type FirewallStatus = { state: string; id?: string; by?: string; message?: string; deadline?: number; enabled?: boolean; busy?: boolean };

export type Firewall = {
    config: { enabled: boolean; management_networks: string[] };
    rules: FirewallRule[];
    routers: string[];
    active: { by: string; at: string } | null;
    status: FirewallStatus;
    on: boolean;
    pending: boolean;
    busy: boolean;
    preview: string;
    warnings: string[];
    clientIp: string;
    username: string;
    ready: boolean;
    sshPorts: number[];
};
