import sqlite3
import unittest
from pathlib import Path


SCHEMA = Path(__file__).with_name('schema.sql').read_text(encoding='utf-8')
HOSTS = {'production': 'bazilic63.ru', 'staging': 'staging.bazilic63.ru'}
NOW = 1_795_938_000
SESSION = 'a' * 32
ATTEMPT = 'b' * 32


class MarketingSchemaTest(unittest.TestCase):
    def database(self, mode, enabled=1):
        db = sqlite3.connect(':memory:')
        self.addCleanup(db.close)
        db.executescript(SCHEMA)
        db.execute('INSERT INTO measurement_site VALUES (1, ?, ?, ?)', (mode, HOSTS[mode], enabled))
        db.execute('INSERT INTO consent_revision VALUES (1, ?, NULL)', (NOW - 60,))
        return db

    def session(self, db, session_id=SESSION, version=1):
        db.execute(
            'INSERT INTO measurement_session '
            '(id, consent_version, granted_at, expires_at, entry_page, acquisition) '
            'VALUES (?, ?, ?, ?, ?, ?)',
            (session_id, version, NOW, NOW + 1800, 'home', 'direct_or_unknown'),
        )

    def event(self, db, event_id, kind, received=NOW + 1, **fields):
        db.execute(
            'INSERT INTO measurement_event '
            '(id, session_id, received_at, page_id, kind, emitter, placement, destination, attempt_id) '
            'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            (event_id * 32, SESSION, received, fields.get('page', 'home'), kind,
             fields.get('emitter', 'browser'), fields.get('placement'), fields.get('destination'),
             fields.get('attempt')),
        )

    def test_collection_requires_enabled_host_and_active_consent(self):
        db = self.database('staging', enabled=0)
        with self.assertRaisesRegex(sqlite3.IntegrityError, 'disabled'):
            self.session(db)
        with self.assertRaisesRegex(sqlite3.IntegrityError, 'out of consent'):
            self.event(db, '1', 'page_view')
        db.execute('UPDATE measurement_site SET collection_enabled = 1')
        db.execute('INSERT INTO consent_revision VALUES (2, ?, NULL)', (NOW + 60,))
        with self.assertRaisesRegex(sqlite3.IntegrityError, 'inactive'):
            self.session(db, version=2)
        self.session(db)
        with self.assertRaisesRegex(sqlite3.IntegrityError, 'out of consent'):
            self.event(db, '1', 'page_view', received=NOW + 1800)
        self.event(db, '1', 'page_view')
        db.execute('UPDATE consent_revision SET retired_at = ? WHERE id = 1', (NOW + 60,))
        with self.assertRaisesRegex(sqlite3.IntegrityError, 'out of consent'):
            self.event(db, '2', 'page_view', received=NOW + 60)

    def test_environment_fixed_and_production_does_not_claim_acceptance(self):
        db = self.database('production')
        with self.assertRaisesRegex(sqlite3.IntegrityError, 'fixed'):
            db.execute("UPDATE measurement_site SET mode = 'staging', host = 'staging.bazilic63.ru'")
        with self.assertRaisesRegex(sqlite3.IntegrityError, 'fixed'):
            db.execute('DELETE FROM measurement_site')
        with self.assertRaisesRegex(sqlite3.IntegrityError, 'fixed'):
            db.execute("INSERT OR REPLACE INTO measurement_site VALUES (1, 'staging', 'staging.bazilic63.ru', 1)")
        self.session(db)
        self.event(db, '1', 'page_view')
        self.event(db, '6', 'page_view', page='houses')
        self.event(db, '2', 'outbound_click', destination='whatsapp', placement='booking_dialog', attempt=ATTEMPT)
        with self.assertRaisesRegex(sqlite3.IntegrityError, 'unavailable on this host'):
            self.event(db, '3', 'lead_accepted', emitter='server', attempt=ATTEMPT)
        self.assertEqual(db.execute(
            'SELECT mode, seen_sessions, handed_off_sessions, accepted_sessions FROM measurement_funnel_daily'
        ).fetchone(), ('production', 1, 1, None))

    def test_staging_receipt_deduplication_and_withdrawal(self):
        db = self.database('staging')
        self.assertEqual(db.execute('SELECT * FROM measurement_funnel_daily').fetchall(), [])
        self.session(db)
        self.event(db, '1', 'page_view')
        self.event(db, '2', 'booking_opened', placement='hero', attempt=ATTEMPT)
        self.event(db, '3', 'booking_review_ready', attempt=ATTEMPT)
        with self.assertRaises(sqlite3.IntegrityError):
            self.event(db, '4', 'lead_accepted', attempt=ATTEMPT)
        self.event(db, '4', 'lead_accepted', emitter='server', attempt=ATTEMPT)
        with self.assertRaises(sqlite3.IntegrityError):
            self.event(db, '5', 'lead_accepted', emitter='server', attempt=ATTEMPT)
        with self.assertRaises(sqlite3.IntegrityError):
            self.event(db, '1', 'page_view')
        self.assertEqual(db.execute(
            'SELECT seen_sessions, opened_sessions, reviewed_sessions, handed_off_sessions, accepted_sessions '
            'FROM measurement_funnel_daily'
        ).fetchone(), (1, 1, 1, 0, 1))
        db.execute('DELETE FROM measurement_session WHERE id = ?', (SESSION,))
        self.assertEqual(db.execute('SELECT count(*) FROM measurement_event').fetchone()[0], 0)
        self.assertEqual(db.execute('PRAGMA foreign_key_check').fetchall(), [])

    def test_payload_cannot_hold_full_url_or_custom_destination(self):
        db = self.database('staging')
        self.session(db)
        with self.assertRaises(sqlite3.IntegrityError):
            self.event(db, '1', 'page_view', page='/?name=synthetic')
        with self.assertRaises(sqlite3.IntegrityError):
            self.event(db, '2', 'outbound_click', destination='https://invalid.example/')
        with self.assertRaises(sqlite3.IntegrityError):
            self.session(db, session_id='arbitrary-fingerprint')


if __name__ == '__main__':
    unittest.main(verbosity=2)
