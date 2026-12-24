-- MailPortage schema. Applied by the "owner" role; programs use narrower roles:
--   mp_app     customer web pages, sees one tenant at a time (row level security)
--   mp_admin   service administration pages, never sees a sealed password
--   mp_runner  copy service, the only one able to read (still sealed) passwords

CREATE FUNCTION current_tenant() RETURNS uuid LANGUAGE sql STABLE
AS $$ SELECT nullif(current_setting('app.tenant_id', true), '')::uuid $$;

CREATE TABLE settings (
  id                 boolean PRIMARY KEY DEFAULT true CHECK (id),
  product_name       text    NOT NULL DEFAULT '', -- empty: APP_NAME
  operator_name      text    NOT NULL DEFAULT '',
  -- any: customers choose their destination; own: only the servers of this service
  destination_mode   text    NOT NULL DEFAULT 'any' CHECK (destination_mode IN ('any', 'own')),
  own_hosts          text[]  NOT NULL DEFAULT '{}',
  max_running        integer NOT NULL DEFAULT 10 CHECK (max_running BETWEEN 1 AND 200),
  max_per_host       integer NOT NULL DEFAULT 5 CHECK (max_per_host > 0), -- see host_limits
  max_memory_mb      integer NOT NULL DEFAULT 6144 CHECK (max_memory_mb >= 512), -- for all running copies together
  tenant_memory_percent integer NOT NULL DEFAULT 50 CHECK (tenant_memory_percent BETWEEN 10 AND 100), -- share of one customer
  paused             boolean NOT NULL DEFAULT false,
  errors_before_hold integer NOT NULL DEFAULT 10 CHECK (errors_before_hold > 0)
);
INSERT INTO settings DEFAULT VALUES;

-- Servers that accept more, or less, simultaneous copies than the default.
-- The large providers limit each account, not each address.
CREATE TABLE host_limits (
  host        text PRIMARY KEY CHECK (host = lower(host)),
  max_running integer NOT NULL CHECK (max_running > 0)
);
INSERT INTO host_limits VALUES ('imap.gmail.com', 1000), ('outlook.office365.com', 1000);

CREATE TABLE tenants (
  id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  name                text NOT NULL CHECK (length(name) BETWEEN 1 AND 200),
  status              text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'suspended')),
  public_key          bytea NOT NULL CHECK (length(public_key) = 32),
  wrapped_private_key bytea NOT NULL,
  max_running         integer NOT NULL DEFAULT 3 CHECK (max_running > 0),
  max_mailboxes       integer NOT NULL DEFAULT 100 CHECK (max_mailboxes > 0),
  secret_days         integer NOT NULL DEFAULT 30 CHECK (secret_days BETWEEN 1 AND 365),
  always_approve      boolean NOT NULL DEFAULT false,
  trusted             boolean NOT NULL DEFAULT false, -- a first migration was approved
  created_at          timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE users (
  id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id          uuid REFERENCES tenants ON DELETE CASCADE,
  role               text NOT NULL CHECK (role IN ('operator', 'manager', 'viewer')),
  name               text NOT NULL,
  email              text NOT NULL UNIQUE CHECK (email = lower(email)),
  password           text,
  totp_secret        text,
  totp_confirmed_at  timestamptz,
  totp_last_step     bigint NOT NULL DEFAULT 0, -- a code is accepted once
  recovery_codes     text,
  language           text NOT NULL DEFAULT 'en' CHECK (language ~ '^[a-z]{2}$'),
  alerts             boolean NOT NULL DEFAULT true, -- wants the emails about migrations
  link_kind          text CHECK (link_kind IN ('invitation', 'reset')),
  link_hash          text UNIQUE,
  link_expires_at    timestamptz,
  remember_token     text,
  disabled_at        timestamptz,
  last_login_at      timestamptz,
  created_at         timestamptz NOT NULL DEFAULT now(),
  updated_at         timestamptz NOT NULL DEFAULT now(),
  CHECK ((role = 'operator') = (tenant_id IS NULL))
);
CREATE INDEX ON users (tenant_id);

CREATE TABLE tenant_domains (
  domain     text PRIMARY KEY CHECK (domain = lower(domain) AND domain ~ '^[^@\s]+\.[^@\s]+$'),
  tenant_id  uuid NOT NULL REFERENCES tenants ON DELETE CASCADE,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX ON tenant_domains (tenant_id);

CREATE TABLE tls_exceptions (
  tenant_id  uuid NOT NULL REFERENCES tenants ON DELETE CASCADE,
  host       text NOT NULL CHECK (host = lower(host)),
  granted_by uuid REFERENCES users ON DELETE SET NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (tenant_id, host)
);

CREATE TABLE transfers (
  id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id      uuid NOT NULL REFERENCES tenants ON DELETE CASCADE,
  name           text NOT NULL CHECK (length(name) BETWEEN 1 AND 200),
  source_profile text NOT NULL,
  source_host    text NOT NULL CHECK (source_host = lower(source_host)),
  source_port    integer NOT NULL CHECK (source_port IN (143, 993)),
  dest_profile   text NOT NULL,
  dest_host      text NOT NULL CHECK (dest_host = lower(dest_host)),
  dest_port      integer NOT NULL CHECK (dest_port IN (143, 993)),
  include_junk   boolean NOT NULL DEFAULT false,
  include_bin    boolean NOT NULL DEFAULT false,
  after_cutover  boolean NOT NULL DEFAULT false,
  -- after the first copy, new messages are copied every day for this many days
  follow_days    integer NOT NULL DEFAULT 0 CHECK (follow_days BETWEEN 0 AND 90),
  follow_until   timestamptz,
  state          text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft', 'awaiting_approval', 'approved', 'closed')),
  attested_by    uuid REFERENCES users ON DELETE SET NULL,
  attested_name  text,
  attested_at    timestamptz,
  review_note    text, -- why the service refused it; until it is approved, nothing starts without a new review
  created_at     timestamptz NOT NULL DEFAULT now(),
  updated_at     timestamptz NOT NULL DEFAULT now(),
  UNIQUE (id, tenant_id)
);
CREATE INDEX ON transfers (tenant_id);

CREATE TABLE mailboxes (
  id              uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id       uuid NOT NULL,
  transfer_id     uuid NOT NULL,
  source_user     text NOT NULL CHECK (length(source_user) BETWEEN 1 AND 320 AND source_user !~ '[[:cntrl:]]'),
  dest_user       text NOT NULL CHECK (length(dest_user) BETWEEN 3 AND 320 AND dest_user !~ '[[:cntrl:]]'),
  source_host     text CHECK (source_host = lower(source_host)),
  priority        integer NOT NULL DEFAULT 100,
  -- written by the runner and by triggers only
  state           text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft', 'checking', 'ready', 'queued', 'running',
                    'paused_quota', 'success', 'warnings', 'failed', 'stopped')),
  reason          text,
  wanted          boolean NOT NULL DEFAULT false, -- to copy as soon as the transfer is approved
  warnings        text[] NOT NULL DEFAULT '{}', -- found by the last check or copy
  -- seen by the administrator of the destination; null = not looked up
  presence        text CHECK (presence IN ('present', 'absent', 'created')),
  last_success_at timestamptz,
  messages        bigint NOT NULL DEFAULT 0, -- at the source, when last seen
  bytes           bigint NOT NULL DEFAULT 0,
  memory_mb       integer NOT NULL DEFAULT 384,
  created_at      timestamptz NOT NULL DEFAULT now(),
  updated_at      timestamptz NOT NULL DEFAULT now(),
  UNIQUE (id, tenant_id),
  FOREIGN KEY (transfer_id, tenant_id) REFERENCES transfers (id, tenant_id) ON DELETE CASCADE
);
CREATE UNIQUE INDEX ON mailboxes (transfer_id, lower(dest_user));
CREATE INDEX ON mailboxes (tenant_id);

CREATE TABLE secrets (
  mailbox_id uuid NOT NULL,
  tenant_id  uuid NOT NULL,
  side       text NOT NULL CHECK (side IN ('source', 'dest')),
  sealed     bytea NOT NULL,
  expires_at timestamptz NOT NULL DEFAULT now() + interval '30 days',
  created_at timestamptz NOT NULL DEFAULT now(),
  -- chosen by the copy service for a mailbox it creates; given to the customer once
  generated  boolean NOT NULL DEFAULT false,
  handed_at  timestamptz,
  PRIMARY KEY (mailbox_id, side),
  FOREIGN KEY (mailbox_id, tenant_id) REFERENCES mailboxes (id, tenant_id) ON DELETE CASCADE
);
CREATE INDEX ON secrets (expires_at);

-- Microsoft 365 has no mailbox password: the customer registers an application
-- in its own directory and gives its secret, once for the whole transfer.
CREATE TABLE microsoft_apps (
  transfer_id  uuid NOT NULL,
  tenant_id    uuid NOT NULL,
  side         text NOT NULL CHECK (side IN ('source', 'dest')),
  directory_id uuid NOT NULL,
  client_id    uuid NOT NULL,
  sealed       bytea NOT NULL,
  expires_at   timestamptz NOT NULL DEFAULT now() + interval '30 days',
  created_at   timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (transfer_id, side),
  FOREIGN KEY (transfer_id, tenant_id) REFERENCES transfers (id, tenant_id) ON DELETE CASCADE
);

-- Administrator of the destination domain, used to create missing mailboxes and
-- erased as soon as they are created.
CREATE TABLE dest_admins (
  transfer_id uuid PRIMARY KEY,
  tenant_id   uuid NOT NULL,
  host        text NOT NULL CHECK (host = lower(host)),
  admin_user  text NOT NULL CHECK (length(admin_user) BETWEEN 3 AND 320 AND admin_user !~ '[[:cntrl:]]'),
  sealed      bytea NOT NULL,
  expires_at  timestamptz NOT NULL DEFAULT now() + interval '1 day' CHECK (expires_at <= created_at + interval '1 day'),
  created_at  timestamptz NOT NULL DEFAULT now(),
  FOREIGN KEY (transfer_id, tenant_id) REFERENCES transfers (id, tenant_id) ON DELETE CASCADE
);

-- Work of the copy service on a whole transfer.
--   compare   which mailboxes exist at the destination?
--   create    create the missing ones, then test them
--   handover  give the generated passwords, sealed for the key of one web request
CREATE TABLE tasks (
  id          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id   uuid NOT NULL,
  transfer_id uuid NOT NULL,
  kind        text NOT NULL CHECK (kind IN ('compare', 'create', 'handover')),
  state       text NOT NULL DEFAULT 'queued' CHECK (state IN ('queued', 'running', 'done')),
  reason      text, -- null = success
  public_key  bytea CHECK ((kind = 'handover') = (public_key IS NOT NULL) AND length(public_key) = 32),
  result      bytea,
  created_at  timestamptz NOT NULL DEFAULT now(),
  finished_at timestamptz,
  FOREIGN KEY (transfer_id, tenant_id) REFERENCES transfers (id, tenant_id) ON DELETE CASCADE
);
CREATE UNIQUE INDEX tasks_one_active ON tasks (transfer_id) WHERE state <> 'done';
CREATE INDEX ON tasks (transfer_id, created_at DESC);

-- Lines of an imported file that need a correction. Never a password.
CREATE TABLE import_issues (
  id          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id   uuid NOT NULL,
  transfer_id uuid NOT NULL,
  mailbox_id  uuid, -- set when only a password is missing
  line        integer NOT NULL,
  source_user text NOT NULL DEFAULT '',
  dest_user   text NOT NULL DEFAULT '',
  source_host text NOT NULL DEFAULT '',
  codes       text[] NOT NULL,
  other_line  integer,
  FOREIGN KEY (transfer_id, tenant_id) REFERENCES transfers (id, tenant_id) ON DELETE CASCADE,
  FOREIGN KEY (mailbox_id, tenant_id) REFERENCES mailboxes (id, tenant_id) ON DELETE CASCADE
);
CREATE INDEX ON import_issues (transfer_id, line);

CREATE TABLE runs (
  id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  tenant_id      uuid NOT NULL,
  mailbox_id     uuid NOT NULL,
  kind           text NOT NULL CHECK (kind IN ('check', 'sync')),
  state          text NOT NULL DEFAULT 'queued' CHECK (state IN ('queued', 'running', 'done')),
  status         text CHECK (status IN ('success', 'warnings', 'paused_quota', 'failed', 'stopped')),
  reason         text,
  stop_requested boolean NOT NULL DEFAULT false,
  attempt        integer NOT NULL DEFAULT 1,
  priority       integer NOT NULL DEFAULT 100,
  source_host    text NOT NULL DEFAULT '',
  dest_host      text NOT NULL DEFAULT '',
  dest_lock      text NOT NULL DEFAULT '',
  memory_mb      integer NOT NULL DEFAULT 384,
  bytes          bigint NOT NULL DEFAULT 0,
  not_before     timestamptz NOT NULL DEFAULT now(),
  queued_at      timestamptz NOT NULL DEFAULT now(),
  started_at     timestamptz,
  heartbeat_at   timestamptz,
  finished_at    timestamptz,
  exit_code      integer,
  progress       jsonb,
  report         jsonb,
  log            text,
  FOREIGN KEY (mailbox_id, tenant_id) REFERENCES mailboxes (id, tenant_id) ON DELETE CASCADE,
  CHECK ((state = 'done') = (status IS NOT NULL))
);
-- One active run per mailbox, one running copy per destination, whoever the tenant is.
CREATE UNIQUE INDEX runs_one_active ON runs (mailbox_id) WHERE state <> 'done';
CREATE UNIQUE INDEX runs_one_per_destination ON runs (dest_lock) WHERE state = 'running';
CREATE INDEX ON runs (tenant_id, started_at DESC);
CREATE INDEX ON runs (queued_at) WHERE state = 'queued';

-- Bytes read from or written to an account, for providers with a daily limit.
CREATE TABLE account_usage (
  account text NOT NULL, -- hash of side, server and user
  bytes   bigint NOT NULL,
  at      timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX ON account_usage (account, at);

-- Refused passwords. Kept apart from the runs, which a customer may delete:
-- without a limit the service could be used to guess the password of a mailbox.
CREATE TABLE auth_failures (
  account   text NOT NULL,
  tenant_id uuid NOT NULL,
  at        timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX ON auth_failures (account, at);
CREATE INDEX ON auth_failures (tenant_id, at);

CREATE FUNCTION account_key(p_side text, p_host text, p_user text) RETURNS text LANGUAGE sql IMMUTABLE
AS $$ SELECT left(encode(sha256(convert_to(p_side || E'\n' || p_host || E'\n' || lower(p_user), 'UTF8')), 'hex'), 32) $$;

-- Whether a sign-in may be tried. Five refusals an hour stop the customer who
-- caused them; other customers are only stopped by an attack from several sides.
CREATE FUNCTION too_many_refusals(p_tenant uuid, p_accounts text[]) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
  SELECT (SELECT count(*) FROM auth_failures WHERE tenant_id = p_tenant AND at > now() - interval '1 day')
       >= greatest(30, 2 * (SELECT count(*) FROM mailboxes WHERE tenant_id = p_tenant))
    OR EXISTS (SELECT 1 FROM auth_failures WHERE at > now() - interval '1 hour' AND account = ANY (p_accounts)
         GROUP BY account HAVING count(*) >= 20 OR count(*) FILTER (WHERE tenant_id = p_tenant) >= 5)
$$;

-- Per customer: the failures of one must not suspend a server for the others.
CREATE TABLE host_health (
  tenant_id  uuid NOT NULL REFERENCES tenants ON DELETE CASCADE,
  host       text NOT NULL,
  errors     integer NOT NULL DEFAULT 0,
  hold_until timestamptz,
  PRIMARY KEY (tenant_id, host)
);

CREATE TABLE runner_status (
  id           boolean PRIMARY KEY DEFAULT true CHECK (id),
  heartbeat_at timestamptz NOT NULL DEFAULT now(),
  version      text NOT NULL DEFAULT ''
);

-- One row while a situation lasts, so that each one is announced once.
CREATE TABLE alerts (
  kind      text NOT NULL,
  subject   text NOT NULL, -- what it is about: a migration, a server
  tenant_id uuid REFERENCES tenants ON DELETE CASCADE,
  size      integer NOT NULL DEFAULT 0, -- how many accounts, when it was sent
  first_at  timestamptz NOT NULL DEFAULT now(),
  sent_at   timestamptz,
  PRIMARY KEY (kind, subject)
);

CREATE TABLE audit_log (
  id        bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id uuid, -- no foreign key: the trace survives the tenant
  actor_id  uuid,
  actor     text NOT NULL,
  action    text NOT NULL,
  target    text,
  details   jsonb NOT NULL DEFAULT '{}',
  ip        inet,
  at        timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX ON audit_log (tenant_id, at DESC);

CREATE TABLE sessions (
  id            varchar(255) PRIMARY KEY,
  user_id       uuid,
  ip_address    varchar(45),
  user_agent    text,
  payload       text NOT NULL,
  last_activity integer NOT NULL
);
CREATE INDEX ON sessions (user_id);
CREATE INDEX ON sessions (last_activity);
CREATE TABLE cache (key varchar(255) PRIMARY KEY, value text NOT NULL, expiration bigint NOT NULL);
CREATE TABLE cache_locks (key varchar(255) PRIMARY KEY, owner varchar(255) NOT NULL, expiration bigint NOT NULL);

-- Rules -------------------------------------------------------------------

-- The only definition of "may this tenant write to this mailbox?".
CREATE FUNCTION destination_allowed(p_tenant uuid, p_host text, p_user text) RETURNS boolean
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
  s settings;
  d text := lower(substring(p_user FROM '@([^@]+)$'));
  holder uuid;
BEGIN
  SELECT * INTO s FROM settings;
  IF d IS NULL OR p_tenant IS NULL OR p_host IS NULL THEN RETURN false; END IF;
  SELECT tenant_id INTO holder FROM tenant_domains WHERE domain = d;
  IF holder IS NOT NULL AND holder <> p_tenant THEN RETURN false; END IF;
  IF s.destination_mode = 'own' THEN
    RETURN holder IS NOT DISTINCT FROM p_tenant AND coalesce(p_host = ANY (s.own_hosts), false);
  END IF;
  RETURN holder IS NOT DISTINCT FROM p_tenant OR NOT EXISTS (SELECT 1 FROM tenant_domains WHERE tenant_id = p_tenant);
END $$;

CREATE FUNCTION check_mailbox() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
  t transfers;
BEGIN
  SELECT * INTO t FROM transfers WHERE id = NEW.transfer_id AND tenant_id = NEW.tenant_id;
  IF t.id IS NULL OR destination_allowed(NEW.tenant_id, t.dest_host, NEW.dest_user) IS NOT TRUE THEN
    RAISE EXCEPTION 'destination_forbidden' USING ERRCODE = 'MP001';
  END IF;
  -- An approval covers the servers that were reviewed, those of each mailbox included.
  IF t.state IN ('approved', 'awaiting_approval') AND NEW.source_host <> t.source_host
     AND (TG_OP = 'INSERT' OR NEW.source_host IS DISTINCT FROM OLD.source_host)
     AND NOT EXISTS (SELECT 1 FROM mailboxes m WHERE m.transfer_id = t.id AND m.source_host = NEW.source_host AND m.id <> NEW.id)
     AND NOT (SELECT trusted AND NOT always_approve FROM tenants WHERE id = t.tenant_id) THEN
    UPDATE transfers SET state = 'draft', updated_at = clock_timestamp() WHERE id = t.id;
  END IF;
  IF TG_OP = 'INSERT' THEN
    PERFORM 1 FROM tenants WHERE id = NEW.tenant_id FOR UPDATE; -- serialises the count
    IF (SELECT count(*) FROM mailboxes WHERE tenant_id = NEW.tenant_id)
       >= (SELECT max_mailboxes FROM tenants WHERE id = NEW.tenant_id) THEN
      RAISE EXCEPTION 'too_many_mailboxes' USING ERRCODE = 'MP002';
    END IF;
  ELSIF NEW.dest_user IS DISTINCT FROM OLD.dest_user THEN
    NEW.presence := NULL;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER mailbox_rules BEFORE INSERT OR UPDATE OF dest_user, source_host, transfer_id, tenant_id ON mailboxes
  FOR EACH ROW EXECUTE FUNCTION check_mailbox();

-- Moving a transfer to another server applies the same rule to all its mailboxes.
CREATE FUNCTION check_transfer() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
BEGIN
  IF EXISTS (SELECT 1 FROM mailboxes m WHERE m.transfer_id = NEW.id
             AND destination_allowed(NEW.tenant_id, NEW.dest_host, m.dest_user) IS NOT TRUE) THEN
    RAISE EXCEPTION 'destination_forbidden' USING ERRCODE = 'MP001';
  END IF;
  -- An approval covers the servers that were reviewed, not the next ones.
  IF NEW.state <> 'closed' AND (NEW.source_host, NEW.dest_host) IS DISTINCT FROM (OLD.source_host, OLD.dest_host) THEN
    NEW.state := 'draft';
  END IF;
  IF NEW.dest_host IS DISTINCT FROM OLD.dest_host THEN
    DELETE FROM dest_admins WHERE transfer_id = NEW.id;
    UPDATE mailboxes SET presence = NULL WHERE transfer_id = NEW.id;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER transfer_rules BEFORE UPDATE OF source_host, dest_host ON transfers
  FOR EACH ROW EXECUTE FUNCTION check_transfer();

-- Everything that must hold before a run enters the queue, whoever inserts it.
CREATE FUNCTION prepare_run() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
  m mailboxes; t transfers; c tenants;
BEGIN
  SELECT * INTO m FROM mailboxes WHERE id = NEW.mailbox_id AND tenant_id = NEW.tenant_id;
  IF m.id IS NULL THEN RAISE EXCEPTION 'unknown_mailbox' USING ERRCODE = 'MP003'; END IF;
  -- Locked: the end of the migration must not erase the passwords meanwhile.
  SELECT * INTO t FROM transfers WHERE id = m.transfer_id FOR SHARE;
  SELECT * INTO c FROM tenants WHERE id = m.tenant_id;
  IF c.status <> 'active' THEN RAISE EXCEPTION 'tenant_suspended' USING ERRCODE = 'MP004'; END IF;
  IF t.attested_at IS NULL THEN RAISE EXCEPTION 'not_attested' USING ERRCODE = 'MP005'; END IF;
  IF t.state = 'closed' OR (NEW.kind = 'sync' AND t.state <> 'approved') THEN
    RAISE EXCEPTION 'not_approved' USING ERRCODE = 'MP006';
  END IF;
  IF destination_allowed(m.tenant_id, t.dest_host, m.dest_user) IS NOT TRUE THEN
    RAISE EXCEPTION 'destination_forbidden' USING ERRCODE = 'MP001';
  END IF;
  IF (t.source_profile = 'microsoft' AND NOT EXISTS (SELECT 1 FROM microsoft_apps a WHERE a.transfer_id = t.id AND a.side = 'source' AND a.expires_at > now()))
     OR (t.dest_profile = 'microsoft' AND NOT EXISTS (SELECT 1 FROM microsoft_apps a WHERE a.transfer_id = t.id AND a.side = 'dest' AND a.expires_at > now())) THEN
    RAISE EXCEPTION 'microsoft_access_missing' USING ERRCODE = 'MP009';
  END IF;
  IF (t.source_profile <> 'microsoft' AND NOT EXISTS (SELECT 1 FROM secrets WHERE mailbox_id = m.id AND side = 'source' AND expires_at > now()))
     OR (t.dest_profile <> 'microsoft' AND NOT EXISTS (SELECT 1 FROM secrets WHERE mailbox_id = m.id AND side = 'dest' AND expires_at > now())) THEN
    RAISE EXCEPTION 'passwords_missing' USING ERRCODE = 'MP007';
  END IF;
  -- Checked again when the run is taken from the queue.
  IF too_many_refusals(m.tenant_id, ARRAY[account_key('source', coalesce(m.source_host, t.source_host), m.source_user),
       account_key('dest', t.dest_host, m.dest_user)]) THEN
    RAISE EXCEPTION 'too_many_attempts' USING ERRCODE = 'MP008';
  END IF;
  NEW.priority := m.priority;
  NEW.memory_mb := m.memory_mb;
  NEW.bytes := m.bytes;
  NEW.source_host := coalesce(m.source_host, t.source_host);
  NEW.dest_host := t.dest_host;
  -- A check writes nothing, and has not proved yet that it may open the mailbox.
  NEW.dest_lock := CASE WHEN NEW.kind = 'check' THEN 'check ' || m.id ELSE t.dest_host || E'\n' || lower(m.dest_user) END;
  UPDATE mailboxes SET state = CASE
      WHEN NEW.kind = 'check' THEN 'checking'
      WHEN NEW.reason = 'transfer_limit' THEN 'paused_quota'
      ELSE 'queued' END,
    reason = NEW.reason, updated_at = now() WHERE id = m.id;
  RETURN NEW;
END $$;
CREATE TRIGGER run_rules BEFORE INSERT ON runs FOR EACH ROW EXECUTE FUNCTION prepare_run();

CREATE FUNCTION prepare_task() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
  t transfers; a dest_admins;
BEGIN
  SELECT * INTO t FROM transfers WHERE id = NEW.transfer_id AND tenant_id = NEW.tenant_id FOR UPDATE;
  IF t.id IS NULL THEN RAISE EXCEPTION 'unknown_mailbox' USING ERRCODE = 'MP003'; END IF;
  IF (SELECT status FROM tenants WHERE id = t.tenant_id) <> 'active' THEN RAISE EXCEPTION 'tenant_suspended' USING ERRCODE = 'MP004'; END IF;
  IF t.attested_at IS NULL THEN RAISE EXCEPTION 'not_attested' USING ERRCODE = 'MP005'; END IF;
  IF t.state = 'closed' THEN RAISE EXCEPTION 'not_approved' USING ERRCODE = 'MP006'; END IF;
  IF EXISTS (SELECT 1 FROM tasks WHERE transfer_id = t.id AND state <> 'done') THEN
    RAISE EXCEPTION 'task_running' USING ERRCODE = 'MP012';
  END IF;
  IF NEW.kind = 'handover' THEN RETURN NEW; END IF;

  SELECT * INTO a FROM dest_admins WHERE transfer_id = t.id AND expires_at > now();
  IF a.transfer_id IS NULL OR t.dest_profile <> 'smartermail' THEN
    RAISE EXCEPTION 'admin_access_missing' USING ERRCODE = 'MP010';
  END IF;
  IF destination_allowed(t.tenant_id, a.host, a.admin_user) IS NOT TRUE THEN
    RAISE EXCEPTION 'destination_forbidden' USING ERRCODE = 'MP001';
  END IF;
  IF too_many_refusals(t.tenant_id, ARRAY[account_key('admin', a.host, a.admin_user)]) THEN
    RAISE EXCEPTION 'too_many_attempts' USING ERRCODE = 'MP008';
  END IF;
  IF NEW.kind = 'create' THEN
    UPDATE mailboxes m SET state = 'checking', reason = NULL, updated_at = now() WHERE m.transfer_id = t.id AND m.presence = 'absent'
      AND NOT EXISTS (SELECT 1 FROM runs r WHERE r.mailbox_id = m.id AND r.state <> 'done');
    IF NOT FOUND THEN RAISE EXCEPTION 'nothing_to_create' USING ERRCODE = 'MP011'; END IF;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER task_rules BEFORE INSERT ON tasks FOR EACH ROW EXECUTE FUNCTION prepare_task();

-- The customer asks; the state is decided here, not by the web application.
CREATE FUNCTION request_launch(p_transfer uuid) RETURNS text
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
  r text;
BEGIN
  -- A few migrations at a time: the list of the service must stay readable.
  IF (SELECT count(*) FROM transfers WHERE tenant_id = current_tenant() AND state = 'awaiting_approval' AND id <> p_transfer) >= 20 THEN
    RAISE EXCEPTION 'too_many_waiting' USING ERRCODE = 'MP013';
  END IF;
  UPDATE transfers t SET updated_at = now(),
    follow_until = CASE WHEN t.follow_days > 0 THEN now() + make_interval(days => t.follow_days) END,
    state = CASE WHEN t.state = 'approved' OR (c.trusted AND NOT c.always_approve AND t.review_note IS NULL) THEN 'approved' ELSE 'awaiting_approval' END
  FROM tenants c
  WHERE t.id = p_transfer AND t.tenant_id = current_tenant() AND c.id = t.tenant_id
    AND t.state <> 'closed' AND t.attested_at IS NOT NULL
  RETURNING t.state INTO r;
  RETURN r;
END $$;

-- The customer has finished: no more daily copy, and nothing left to steal.
CREATE FUNCTION finish_transfer(p_transfer uuid) RETURNS boolean
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
BEGIN
  PERFORM 1 FROM transfers WHERE id = p_transfer AND tenant_id = current_tenant() FOR UPDATE;
  IF NOT FOUND THEN RETURN false; END IF;
  IF EXISTS (SELECT 1 FROM runs r JOIN mailboxes m ON m.id = r.mailbox_id WHERE m.transfer_id = p_transfer AND r.state <> 'done')
     OR EXISTS (SELECT 1 FROM tasks WHERE transfer_id = p_transfer AND state <> 'done') THEN
    RAISE EXCEPTION 'copies_running' USING ERRCODE = 'MP014';
  END IF;
  -- A password chosen by the service exists nowhere else until it is handed over.
  IF EXISTS (SELECT 1 FROM secrets s JOIN mailboxes m ON m.id = s.mailbox_id WHERE m.transfer_id = p_transfer
      AND s.generated AND s.handed_at IS NULL AND s.expires_at > now()) THEN
    RAISE EXCEPTION 'passwords_not_taken' USING ERRCODE = 'MP015';
  END IF;
  UPDATE transfers SET follow_until = NULL, updated_at = now() WHERE id = p_transfer;
  UPDATE mailboxes SET wanted = false WHERE transfer_id = p_transfer AND wanted;
  DELETE FROM secrets s USING mailboxes m WHERE m.id = s.mailbox_id AND m.transfer_id = p_transfer;
  DELETE FROM microsoft_apps WHERE transfer_id = p_transfer;
  DELETE FROM dest_admins WHERE transfer_id = p_transfer;
  RETURN true;
END $$;

-- Called by the copy service: starts what was waiting for an approval, then the
-- daily copy of new messages. A mailbox that breaks a rule does not stop the others.
CREATE FUNCTION queue_waiting() RETURNS integer
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
  m record;
  n integer := 0;
BEGIN
  FOR m IN
    SELECT b.id, b.tenant_id, b.wanted FROM mailboxes b JOIN transfers t ON t.id = b.transfer_id JOIN tenants c ON c.id = b.tenant_id
    WHERE t.state = 'approved' AND c.status = 'active'
      AND NOT EXISTS (SELECT 1 FROM runs r WHERE r.mailbox_id = b.id AND r.state <> 'done')
      AND (b.wanted OR (t.follow_until > now() AND b.state IN ('success', 'warnings')
        AND (SELECT max(r.finished_at) FROM runs r WHERE r.mailbox_id = b.id) < now() - interval '24 hours'))
    LIMIT 500
  LOOP
    -- The migration first, then its mailbox, as finish_transfer does; it may have ended meanwhile.
    PERFORM 1 FROM transfers t JOIN mailboxes b ON b.transfer_id = t.id WHERE b.id = m.id FOR SHARE OF t;
    CONTINUE WHEN NOT EXISTS (SELECT 1 FROM mailboxes b JOIN transfers t ON t.id = b.transfer_id WHERE b.id = m.id AND (b.wanted OR t.follow_until > now()));
    UPDATE mailboxes SET wanted = false WHERE id = m.id;
    BEGIN
      INSERT INTO runs (tenant_id, mailbox_id, kind) VALUES (m.tenant_id, m.id, 'sync');
      n := n + 1;
    EXCEPTION WHEN OTHERS THEN
      IF SQLSTATE LIKE 'MP%' THEN
        UPDATE mailboxes SET state = 'failed', reason = SQLERRM, updated_at = now() WHERE id = m.id;
      ELSE
        RAISE;
      END IF;
    END;
  END LOOP;
  RETURN n;
END $$;

-- Sign-in happens before the tenant is known. A suspended customer has no access.
CREATE FUNCTION open_account(u users) RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
AS $$ SELECT u.disabled_at IS NULL AND (u.tenant_id IS NULL OR EXISTS (SELECT 1 FROM tenants t WHERE t.id = u.tenant_id AND t.status = 'active')) $$;
CREATE FUNCTION auth_user_by_email(p_email text) RETURNS SETOF users
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
AS $$ SELECT * FROM users u WHERE email = lower(p_email) AND open_account(u) $$;
CREATE FUNCTION auth_user_by_id(p_id uuid) RETURNS SETOF users
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
AS $$ SELECT * FROM users u WHERE id = p_id AND open_account(u) $$;

CREATE FUNCTION auth_user_by_link(p_hash text) RETURNS SETOF users
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
AS $$ SELECT * FROM users u WHERE link_hash = p_hash AND link_expires_at > now() AND open_account(u) $$;

CREATE FUNCTION refuse_change() RETURNS trigger LANGUAGE plpgsql
AS $$ BEGIN RAISE EXCEPTION 'the audit log cannot be changed'; END $$;
CREATE TRIGGER audit_is_append_only BEFORE UPDATE ON audit_log FOR EACH ROW EXECUTE FUNCTION refuse_change();

-- Rights ------------------------------------------------------------------

REVOKE ALL ON ALL FUNCTIONS IN SCHEMA public FROM PUBLIC;
GRANT EXECUTE ON FUNCTION current_tenant() TO mp_app, mp_admin, mp_runner;
GRANT EXECUTE ON FUNCTION destination_allowed(uuid, text, text) TO mp_app, mp_admin, mp_runner;
GRANT EXECUTE ON FUNCTION account_key(text, text, text), too_many_refusals(uuid, text[]), queue_waiting() TO mp_runner;
GRANT EXECUTE ON FUNCTION request_launch(uuid), finish_transfer(uuid) TO mp_app;
GRANT EXECUTE ON FUNCTION auth_user_by_email(text), auth_user_by_id(uuid), auth_user_by_link(text) TO mp_app;

ALTER TABLE tenants        ENABLE ROW LEVEL SECURITY;
ALTER TABLE users          ENABLE ROW LEVEL SECURITY;
ALTER TABLE tenant_domains ENABLE ROW LEVEL SECURITY;
ALTER TABLE tls_exceptions ENABLE ROW LEVEL SECURITY;
ALTER TABLE transfers      ENABLE ROW LEVEL SECURITY;
ALTER TABLE mailboxes      ENABLE ROW LEVEL SECURITY;
ALTER TABLE secrets        ENABLE ROW LEVEL SECURITY;
ALTER TABLE microsoft_apps ENABLE ROW LEVEL SECURITY;
ALTER TABLE dest_admins    ENABLE ROW LEVEL SECURITY;
ALTER TABLE tasks          ENABLE ROW LEVEL SECURITY;
ALTER TABLE import_issues  ENABLE ROW LEVEL SECURITY;
ALTER TABLE runs           ENABLE ROW LEVEL SECURITY;
ALTER TABLE audit_log      ENABLE ROW LEVEL SECURITY;

CREATE POLICY own ON tenants        TO mp_app USING (id = current_tenant());
CREATE POLICY own ON users          TO mp_app USING (tenant_id = current_tenant());
CREATE POLICY own ON tenant_domains TO mp_app USING (tenant_id = current_tenant());
CREATE POLICY own ON tls_exceptions TO mp_app USING (tenant_id = current_tenant());
CREATE POLICY own ON transfers      TO mp_app USING (tenant_id = current_tenant());
CREATE POLICY own ON mailboxes      TO mp_app USING (tenant_id = current_tenant());
CREATE POLICY own ON secrets        TO mp_app USING (tenant_id = current_tenant());
CREATE POLICY own ON microsoft_apps TO mp_app USING (tenant_id = current_tenant());
CREATE POLICY own ON dest_admins    TO mp_app USING (tenant_id = current_tenant());
CREATE POLICY own ON tasks          TO mp_app USING (tenant_id = current_tenant());
CREATE POLICY own ON import_issues  TO mp_app USING (tenant_id = current_tenant());
CREATE POLICY own ON runs           TO mp_app USING (tenant_id = current_tenant());
CREATE POLICY own ON audit_log      TO mp_app USING (tenant_id = current_tenant());

CREATE POLICY every ON tenants        TO mp_admin, mp_runner USING (true);
CREATE POLICY every ON users          TO mp_admin USING (true);
CREATE POLICY every ON tenant_domains TO mp_admin USING (true);
CREATE POLICY every ON tls_exceptions TO mp_admin, mp_runner USING (true);
CREATE POLICY every ON transfers      TO mp_admin, mp_runner USING (true);
CREATE POLICY every ON mailboxes      TO mp_admin, mp_runner USING (true);
CREATE POLICY every ON secrets        TO mp_admin, mp_runner USING (true);
CREATE POLICY every ON microsoft_apps TO mp_admin, mp_runner USING (true);
CREATE POLICY every ON dest_admins    TO mp_runner USING (true);
CREATE POLICY every ON tasks          TO mp_runner USING (true);
CREATE POLICY every ON runs           TO mp_admin, mp_runner USING (true);
CREATE POLICY every ON audit_log      TO mp_admin, mp_runner USING (true);

-- Customer pages. No right on wrapped keys, none to read a sealed password,
-- none to write a state or a result.
GRANT SELECT ON settings, runner_status TO mp_app;
GRANT SELECT (id, name, status, public_key, max_running, max_mailboxes, secret_days, always_approve, trusted, created_at) ON tenants TO mp_app;
GRANT SELECT, INSERT, UPDATE, DELETE ON users TO mp_app;
GRANT SELECT ON tenant_domains, tls_exceptions TO mp_app;
GRANT SELECT, DELETE ON transfers TO mp_app;
GRANT INSERT (id, tenant_id, name, source_profile, source_host, source_port, dest_profile, dest_host, dest_port, include_junk,
  include_bin, after_cutover, follow_days, attested_by, attested_name, attested_at, created_at, updated_at) ON transfers TO mp_app;
GRANT UPDATE (name, source_profile, source_host, source_port, dest_profile, dest_host, dest_port, include_junk,
  include_bin, after_cutover, follow_days, attested_by, attested_name, attested_at, updated_at) ON transfers TO mp_app;
GRANT SELECT, DELETE ON mailboxes TO mp_app;
GRANT INSERT (id, tenant_id, transfer_id, source_user, dest_user, source_host, priority, created_at, updated_at) ON mailboxes TO mp_app;
GRANT UPDATE (source_user, dest_user, source_host, priority, wanted, updated_at) ON mailboxes TO mp_app;
GRANT SELECT (mailbox_id, tenant_id, side, expires_at, created_at, generated, handed_at), DELETE ON secrets TO mp_app;
GRANT INSERT (mailbox_id, tenant_id, side, sealed, expires_at) ON secrets TO mp_app;
GRANT SELECT (transfer_id, tenant_id, side, directory_id, client_id, expires_at, created_at), DELETE ON microsoft_apps TO mp_app;
GRANT INSERT (transfer_id, tenant_id, side, directory_id, client_id, sealed, expires_at) ON microsoft_apps TO mp_app;
GRANT SELECT (transfer_id, tenant_id, host, admin_user, expires_at, created_at), DELETE ON dest_admins TO mp_app;
GRANT INSERT (transfer_id, tenant_id, host, admin_user, sealed) ON dest_admins TO mp_app;
GRANT SELECT, DELETE ON tasks TO mp_app;
GRANT INSERT (id, tenant_id, transfer_id, kind, public_key) ON tasks TO mp_app;
GRANT SELECT, INSERT, DELETE ON import_issues TO mp_app;
GRANT SELECT ON runs TO mp_app;
GRANT INSERT (id, tenant_id, mailbox_id, kind) ON runs TO mp_app;
GRANT UPDATE (stop_requested) ON runs TO mp_app;
GRANT SELECT, INSERT ON audit_log TO mp_app;
GRANT SELECT, INSERT, UPDATE, DELETE ON sessions, cache, cache_locks TO mp_app;

-- Administration pages.
GRANT SELECT, UPDATE ON settings TO mp_admin;
GRANT SELECT, INSERT, UPDATE, DELETE ON host_limits TO mp_admin;
GRANT SELECT (id, name, status, public_key, max_running, max_mailboxes, secret_days, always_approve, trusted, created_at),
  INSERT, DELETE ON tenants TO mp_admin;
GRANT UPDATE (name, status, max_running, max_mailboxes, secret_days, always_approve, trusted) ON tenants TO mp_admin;
GRANT SELECT, INSERT, UPDATE, DELETE ON users, tenant_domains, tls_exceptions TO mp_admin;
GRANT SELECT ON transfers, mailboxes, runs, audit_log, host_health, runner_status TO mp_admin;
GRANT UPDATE (state, review_note, updated_at) ON transfers TO mp_admin;
GRANT UPDATE (stop_requested) ON runs TO mp_admin;
GRANT SELECT (mailbox_id, tenant_id, side, expires_at, created_at), DELETE ON secrets TO mp_admin;
GRANT INSERT ON audit_log TO mp_admin;
GRANT UPDATE, DELETE ON host_health TO mp_admin;
GRANT SELECT, INSERT, UPDATE, DELETE ON alerts TO mp_admin;

-- Copy service.
GRANT SELECT ON settings, host_limits, tenants, tls_exceptions, transfers, mailboxes, secrets TO mp_runner;
GRANT UPDATE (state, reason, warnings, presence, last_success_at, messages, bytes, memory_mb, updated_at) ON mailboxes TO mp_runner;
GRANT INSERT ON secrets TO mp_runner;
GRANT UPDATE (handed_at) ON secrets TO mp_runner;
GRANT SELECT, DELETE ON dest_admins TO mp_runner;
GRANT SELECT, UPDATE, DELETE ON tasks TO mp_runner;
GRANT UPDATE (expires_at), DELETE ON secrets, microsoft_apps TO mp_runner;
GRANT SELECT ON microsoft_apps TO mp_runner;
GRANT SELECT (transfer_id, tenant_id, side, directory_id, client_id, expires_at, created_at), DELETE ON microsoft_apps TO mp_admin;
GRANT SELECT, INSERT, UPDATE ON runs TO mp_runner;
GRANT SELECT, INSERT, DELETE ON account_usage, auth_failures TO mp_runner;
GRANT SELECT, DELETE ON auth_failures TO mp_admin;
GRANT SELECT, INSERT, UPDATE ON host_health, runner_status TO mp_runner;
GRANT INSERT ON audit_log TO mp_runner;
