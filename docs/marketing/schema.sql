PRAGMA foreign_keys = ON;

BEGIN;

CREATE TABLE measurement_site (
  id INTEGER PRIMARY KEY CHECK (id = 1),
  mode TEXT NOT NULL CHECK (mode IN ('production', 'staging')),
  host TEXT NOT NULL,
  collection_enabled INTEGER NOT NULL DEFAULT 0 CHECK (collection_enabled IN (0, 1)),
  CHECK ((mode = 'production' AND host = 'bazilic63.ru') OR
         (mode = 'staging' AND host = 'staging.bazilic63.ru'))
) STRICT;

CREATE TRIGGER measurement_site_once
BEFORE INSERT ON measurement_site
WHEN EXISTS (SELECT 1 FROM measurement_site)
BEGIN
  SELECT RAISE(ABORT, 'measurement site identity is fixed');
END;

CREATE TRIGGER measurement_site_fixed_identity
BEFORE UPDATE OF id, mode, host ON measurement_site
BEGIN
  SELECT RAISE(ABORT, 'measurement site identity is fixed');
END;

CREATE TRIGGER measurement_site_keep_identity
BEFORE DELETE ON measurement_site
BEGIN
  SELECT RAISE(ABORT, 'measurement site identity is fixed');
END;

CREATE TABLE measurement_page (
  id TEXT PRIMARY KEY,
  path TEXT NOT NULL UNIQUE
) STRICT;

INSERT INTO measurement_page VALUES
  ('home', '/'), ('houses', '/doma/'), ('house_35', '/doma/35-m2/'),
  ('house_75', '/doma/75-m2/'), ('spa', '/basseyn-i-banya/'), ('directions', '/kak-dobratsya/');

CREATE TABLE measurement_campaign (
  id INTEGER PRIMARY KEY CHECK (id > 0)
) STRICT;

CREATE TABLE consent_revision (
  id INTEGER PRIMARY KEY CHECK (id > 0),
  effective_at INTEGER NOT NULL CHECK (effective_at > 0),
  retired_at INTEGER CHECK (retired_at > effective_at)
) STRICT;

CREATE TABLE measurement_session (
  id TEXT PRIMARY KEY CHECK (length(id) = 32 AND id NOT GLOB '*[^0-9a-f]*'),
  site_id INTEGER NOT NULL DEFAULT 1 REFERENCES measurement_site(id),
  consent_version INTEGER NOT NULL REFERENCES consent_revision(id),
  granted_at INTEGER NOT NULL CHECK (granted_at > 0),
  expires_at INTEGER NOT NULL CHECK (expires_at > granted_at AND expires_at <= granted_at + 1800),
  entry_page TEXT NOT NULL REFERENCES measurement_page(id),
  acquisition TEXT NOT NULL CHECK (acquisition IN (
    'direct_or_unknown', 'organic_yandex', 'organic_google', 'organic_other',
    'referral_other', 'social_vk', 'social_telegram', 'paid'
  )),
  campaign_id INTEGER REFERENCES measurement_campaign(id),
  CHECK (campaign_id IS NULL OR acquisition = 'paid')
) STRICT;

CREATE TRIGGER measurement_session_active_consent
BEFORE INSERT ON measurement_session
WHEN NOT EXISTS (
  SELECT 1 FROM consent_revision AS policy, measurement_site AS site
  WHERE site.id = NEW.site_id AND site.collection_enabled = 1
    AND policy.id = NEW.consent_version AND policy.effective_at <= NEW.granted_at
    AND (policy.retired_at IS NULL OR NEW.granted_at < policy.retired_at)
)
BEGIN
  SELECT RAISE(ABORT, 'measurement is disabled or consent revision is inactive');
END;

CREATE TABLE measurement_event (
  id TEXT PRIMARY KEY CHECK (length(id) = 32 AND id NOT GLOB '*[^0-9a-f]*'),
  session_id TEXT NOT NULL REFERENCES measurement_session(id) ON DELETE CASCADE,
  received_at INTEGER NOT NULL CHECK (received_at > 0),
  page_id TEXT NOT NULL REFERENCES measurement_page(id),
  kind TEXT NOT NULL CHECK (kind IN ('page_view', 'booking_opened', 'booking_review_ready', 'outbound_click', 'lead_accepted')),
  emitter TEXT NOT NULL CHECK (emitter IN ('browser', 'server')),
  placement TEXT CHECK (placement IN (
    'header', 'mobile_menu', 'hero', 'house_card', 'contacts', 'footer', 'mobile_bar',
    'final_cta', 'booking_dialog', 'landing_cta', 'page_copy', 'reviews'
  )),
  house TEXT CHECK (house IN ('house_35', 'house_75', 'both', 'unspecified')),
  destination TEXT CHECK (destination IN ('phone', 'whatsapp', 'telegram', 'vk', 'yandex_travel', 'yandex_maps', 'rzd', 's7')),
  attempt_id TEXT CHECK (length(attempt_id) = 32 AND attempt_id NOT GLOB '*[^0-9a-f]*'),
  CHECK ((kind = 'outbound_click') = (destination IS NOT NULL)),
  CHECK ((kind = 'lead_accepted') = (emitter = 'server')),
  CHECK (kind NOT IN ('booking_opened', 'booking_review_ready', 'lead_accepted') OR attempt_id IS NOT NULL),
  CHECK (kind <> 'page_view' OR (attempt_id IS NULL AND placement IS NULL AND house IS NULL)),
  CHECK (kind NOT IN ('booking_opened', 'booking_review_ready', 'lead_accepted') OR page_id = 'home')
) STRICT;

CREATE TRIGGER measurement_event_collection_gate
BEFORE INSERT ON measurement_event
WHEN NOT EXISTS (
  SELECT 1 FROM measurement_session AS session
  JOIN measurement_site AS site ON site.id = session.site_id
  JOIN consent_revision AS policy ON policy.id = session.consent_version
  WHERE session.id = NEW.session_id AND site.collection_enabled = 1
    AND NEW.received_at >= session.granted_at AND NEW.received_at < session.expires_at
    AND (policy.retired_at IS NULL OR NEW.received_at < policy.retired_at)
    AND (NEW.kind <> 'lead_accepted' OR site.mode = 'staging')
)
BEGIN
  SELECT RAISE(ABORT, 'measurement is disabled, out of consent, or unavailable on this host');
END;

CREATE INDEX measurement_event_time ON measurement_event(received_at, kind);
CREATE INDEX measurement_event_session ON measurement_event(session_id, received_at);
CREATE INDEX measurement_session_retention ON measurement_session(granted_at);
CREATE UNIQUE INDEX measurement_event_attempt_stage
  ON measurement_event(session_id, attempt_id, kind)
  WHERE attempt_id IS NOT NULL AND kind IN ('booking_opened', 'booking_review_ready', 'lead_accepted');

CREATE VIEW measurement_funnel_daily AS
SELECT date(session.granted_at, 'unixepoch', '+4 hours') AS cohort_day_samara,
       site.mode, session.entry_page, session.acquisition, session.campaign_id,
       count(DISTINCT CASE WHEN event.kind = 'page_view' THEN session.id END) AS seen_sessions,
       count(DISTINCT CASE WHEN event.kind = 'booking_opened' THEN session.id END) AS opened_sessions,
       count(DISTINCT CASE WHEN event.kind = 'booking_review_ready' THEN session.id END) AS reviewed_sessions,
       count(DISTINCT CASE WHEN event.kind = 'outbound_click' AND event.attempt_id IS NOT NULL
                                AND event.destination = 'whatsapp' THEN session.id END) AS handed_off_sessions,
       CASE WHEN site.mode = 'staging' THEN
         count(DISTINCT CASE WHEN event.kind = 'lead_accepted' THEN session.id END)
       END AS accepted_sessions
FROM measurement_session AS session
JOIN measurement_site AS site ON site.id = session.site_id
JOIN measurement_event AS event ON event.session_id = session.id
GROUP BY cohort_day_samara, site.mode, session.entry_page, session.acquisition, session.campaign_id;

PRAGMA user_version = 1;

COMMIT;
