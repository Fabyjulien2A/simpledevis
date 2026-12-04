"""Reconcile the audit CSV with local PHPUnit logs. Export structured fields only."""

import argparse
from collections import Counter
import csv
from dataclasses import dataclass
import hashlib
import json
from pathlib import Path
import re
import xml.etree.ElementTree as ET


HERE = Path(__file__).resolve().parent
TITLE_FIELD = 'Cas Pest et jeu de donn\u00e9es'
OAUTH_REPLACEMENTS = {
    'it preserves existing credentials instead of replacing another environment': (
        'it refuses an incompatible existing OAuth context without any remote request with data set "dataset "environment""',
        'M\u00eame refus du changement d\u2019environnement, avec contr\u00f4le d\u2019absence de requ\u00eate.',
    ),
    'it preserves reception cursors when reconnecting the same OAuth company': (
        'it preserves reception cursors when reconnecting the same OAuth company with data set "dataset "qualified connection""',
        'M\u00eame reconnexion qualifi\u00e9e, d\u00e9clin\u00e9e aussi sur une connexion h\u00e9rit\u00e9e.',
    ),
    'it rotates under a transaction and reuses the winner tokens for a stale second worker': (
        'it rotates after committing the sandbox claim and reuses the winner tokens for a stale second worker',
        'M\u00eame concurrence entre workers. Le POST suit d\u00e9sormais la r\u00e9servation valid\u00e9e en transaction.',
    ),
    # The old title contains an identifier. Match its hash without publishing the value again.
    '25324df0e12cfc48b2b211c747b5e69409415ea2d808d3cba24f92946fc3d691': (
        'it rejects a remote identity or environment mismatch without overwriting an existing connection with data set "([\'000000001\'])"',
        'M\u00eame refus du num\u00e9ro distant tiers, avec le num\u00e9ro sandbox de la fixture.',
    ),
    'it rejects a remote identity or environment mismatch without overwriting an existing connection with data set "([\'sandbox\'])"': (
        'it rejects a remote identity or environment mismatch without overwriting an existing connection with data set "([\'fr_siren\'])"',
        'M\u00eame refus du sch\u00e9ma distant incompatible avec le sch\u00e9ma attendu par la fixture.',
    ),
}


def normalize(value, delimiter):
    return re.sub(r'[/\\]+', lambda _: delimiter, value)


@dataclass(frozen=True)
class Case:
    file: str
    suite: str
    name: str
    status: str
    assertions: int

    @property
    def identity(self):
        return self.file, self.suite, self.name

    @property
    def id(self):
        return hashlib.sha256('\0'.join(self.identity).encode()).hexdigest()

    @property
    def pest_event_id(self):
        method, _, dataset = self.name.partition(' with data set ')
        if dataset.startswith('"') and dataset.endswith('"'):
            dataset = dataset[1:-1]
        dataset = dataset.removeprefix('#')
        slug = re.sub(r'[^a-zA-Z0-9_\u0080-\U0010ffff]', '_', method.replace('_', '__'))
        return f'P\\{self.suite}::__pest_evaluable_{slug}' + (f'#{dataset}' if dataset else '')


def junit_cases(path):
    text = path.read_bytes().decode('utf-8', errors='surrogateescape')
    # Pest can truncate a dataset label in the middle of a UTF-8 character.
    # Keep the offending bytes in the identity as ASCII escapes.
    text, invalid_bytes = re.subn(
        r'[\udc80-\udcff]', lambda match: f'\\x{ord(match[0]) - 0xdc00:02x}', text,
    )
    root = ET.fromstring(text)
    cases = []
    for node in root.iter('testcase'):
        status = next((tag for tag in ('error', 'failure', 'skipped') if node.find(tag) is not None), 'passed')
        file = normalize(node.attrib['file'].split('::', 1)[0], '/')
        # PHPUnit may emit an absolute path when a class did not prepare correctly.
        file = file[file.index('tests/'):]
        cases.append(Case(file, normalize(node.attrib['class'], '\\'), node.attrib['name'], status,
                          int(node.attrib.get('assertions', '0'))))
    totals = {
        key: sum(int(suite.attrib[key]) for suite in root.findall('testsuite'))
        for key in ('tests', 'assertions', 'errors', 'failures', 'skipped')
    }
    if len(cases) != totals['tests']:
        raise ValueError(f'JUnit test count mismatch in {path.name}')
    totals['junit_invalid_utf8_bytes'] = invalid_bytes
    totals['junit_seconds'] = round(sum(float(s.attrib['time']) for s in root.findall('testsuite')), 3)
    return cases, totals


def event_totals(path):
    issues = Counter()
    outcomes = {}
    affected = {}
    deprecated_methods = Counter()
    runtime = {}
    for line in path.read_text(encoding='utf-8', errors='replace').splitlines():
        if line.startswith('PHPUnit Started ('):
            runtime['versions'] = line.removeprefix('PHPUnit Started (').removesuffix(')')
        match = re.fullmatch(r'Test Suite Loaded \((\d+) tests\)', line)
        if match:
            runtime['discovered'] = int(match[1])
        match = re.fullmatch(r'Test (Considered Risky|Marked Incomplete|Skipped) \((.*)\)', line)
        if match:
            outcomes[normalize_event_id(match[2])] = {
                'Considered Risky': 'risky',
                'Marked Incomplete': 'incomplete',
                'Skipped': 'skipped',
            }[match[1]]
        match = re.match(r'^Test (?:Runner )?Triggered ((?:(?:PHP|PHPUnit) )?(?:Deprecation|Notice|Warning|Error))\b', line)
        if match:
            issues[match[1]] += 1
            event = re.fullmatch(r'Test Triggered [\w ]+ \((.*)\)(?: in .*)?', line)
            if event:
                affected.setdefault(match[1], set()).add(normalize_event_id(event[1]))
        if 'BigDecimal::stripTrailingZeros() is deprecated' in line:
            deprecated_methods['BigDecimal::stripTrailingZeros'] += 1
        if line.startswith('Test Finished ('):
            runtime['finished_events'] = runtime.get('finished_events', 0) + 1
    runtime['affected_tests_by_issue'] = {kind: len(tests) for kind, tests in affected.items()}
    return runtime, issues, outcomes, deprecated_methods


def normalize_event_id(value):
    cls, sep, method = value.partition('::')
    return normalize(cls, '\\') + sep + method


def read_run(directory):
    cases, counts = junit_cases(directory / 'junit.xml')
    runtime, issues, event_status, deprecations = event_totals(directory / 'events.log')
    remaining = set(event_status)
    reconciled = []
    for case in cases:
        event_key = case.pest_event_id
        status = case.status
        if event_key in event_status:
            if status in {'passed', 'skipped'}:
                status = event_status[event_key]
            remaining.discard(event_key)
        reconciled.append(Case(case.file, case.suite, case.name, status, case.assertions))
    if remaining:
        raise ValueError(f'{len(remaining)} skip, incomplete or risk events do not match JUnit')
    index = {case.identity: case for case in reconciled}
    if len(index) != len(cases):
        raise ValueError('Duplicate JUnit test identity')
    counts.update(runtime)
    counts['outcomes'] = dict(Counter(case.status for case in reconciled))
    counts['event_issues'] = dict(issues)
    counts['identified_deprecations'] = dict(deprecations)
    counts['php_exit_code'] = int((directory / 'exit.txt').read_text().strip().split('=')[1])
    counts['php_peak_bytes'] = int((directory / 'memory.txt').read_text())
    console_bytes = (directory / 'output.log').read_bytes()
    console = console_bytes.decode('utf-16' if console_bytes.startswith((b'\xff\xfe', b'\xfe\xff')) else 'utf-8', errors='replace')
    durations = re.findall(r'Duration:\s*([\d.]+)s', console)
    counts['process_seconds'] = float(durations[-1]) if durations else None
    return index, counts


FUNCTIONS = (
    ('OAuth et diagnostics OAuth', r'OAuth|CredentialsDiagnostic|AuthorizationCodeDiagnostic'),
    ('PDF, logos, courriel et t\u00e9l\u00e9chargement', r'Pdf|Logo|OriginalDownload'),
    ('R\u00e9ception et suivi', r'Reception|OutgoingStatus|EventPresentation|EventTimeline'),
    ('Annuaire, routage et v\u00e9rification des parties', r'Directory|Routing|DestinationVerification|PartyVerification|PublicationVerification|SellerIdentifiers'),
    ('CII, qualification et pr\u00e9paration', r'Cii|Payload|Preparation|Eligibility|Fiscal|Franchise|MultiRate|MixedScenario|FrenchInvoiceContext|InvoiceLine'),
    ('\u00c9mission et d\u00e9p\u00f4t', r'Emission|Trial|SandboxInvoiceProfile'),
    ('P\u00e9rim\u00e8tre sandbox et outils hors ligne', r'Sandbox|Tricatel|DocumentaryReference|SuperPdp'),
    ('Facturation, devis, parties et avoirs', r'Invoice|Quote|CreditNote|PartySnapshot'),
)


def family(file):
    stem = Path(file).stem
    return next((name for name, pattern in FUNCTIONS if re.search(pattern, stem, re.IGNORECASE)), 'Autres fonctions et socle')


def compare_historical(normal, random):
    results = []
    with (HERE / 'audit-tests-198-echecs.csv').open(encoding='utf-8-sig', newline='') as stream:
        for line, row in enumerate(csv.DictReader(stream, delimiter=';'), start=2):
            title = row[TITLE_FIELD]
            replaced = None
            if row['Fichier'].endswith('/SuperPdpOAuthTest.php'):
                replaced = OAUTH_REPLACEMENTS.get(title) or OAUTH_REPLACEMENTS.get(hashlib.sha256(title.encode()).hexdigest())
            recorded_title, explanation = replaced or (title, '')
            key = row['Fichier'], normalize(row['Classe'], '\\'), recorded_title
            n, r = normal.get(key), random.get(key) if random is not None else None
            results.append({
                'ligne_csv_audit': line,
                'categorie': row['Cause'],
                'fichier': key[0],
                'classe': key[1],
                'cas_historique': redact_case_label(title),
                'cas_junit': redact_case_label(recorded_title),
                'identite_historique_sha256': hashlib.sha256('\0'.join((*key[:2], title)).encode()).hexdigest(),
                'identite_junit_sha256': (n or r).id if n or r else '',
                'correspondance': 'Equivalent OAuth' if replaced else 'Exacte',
                'justification': explanation,
                'normal': n.status if n else 'absent',
                'aleatoire': (r.status if r else 'absent') if random is not None else '',
            })
    if len(results) != 198:
        raise ValueError('The historical inventory must contain 198 rows')
    return results


def redact_case_label(value):
    value = re.sub(r'[\w.%+-]+@[\w.-]+\.[a-zA-Z]{2,}', '[adresse]', value)
    return re.sub(r'(?<!\d)\d{9,14}(?!\d)', '[identifiant]', value)


def source_fingerprint(project):
    """Fingerprint the staged project sources without reading environment files."""
    roots = ('app', 'bootstrap', 'config', 'database', 'lang', 'public', 'resources', 'routes', 'tests', 'tools')
    individual = ('artisan', 'composer.json', 'composer.lock', 'phpunit.xml', 'superpdp.json',
                  'factures-test/reference-superpdp-tricatel.xml')
    files = [project / name for name in individual]
    for name in roots:
        files.extend(
            path for path in (project / name).rglob('*')
            if path.is_file()
            and not path.relative_to(project).as_posix().startswith(('bootstrap/cache/', 'public/storage/'))
            and not (name == 'database' and '.sqlite' in path.name.lower())
        )
    digests = [
        (path.relative_to(project).as_posix(), hashlib.sha256(path.read_bytes()).hexdigest())
        for path in sorted(files)
    ]
    return hashlib.sha256(''.join(f'{name}\0{digest}\n' for name, digest in digests).encode()).hexdigest()


def write_csv(path, rows):
    with path.open('w', encoding='utf-8-sig', newline='') as stream:
        writer = csv.DictWriter(stream, fieldnames=next(iter(rows)), delimiter=';')
        writer.writeheader()
        writer.writerows(rows)


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument('--normal', type=Path, required=True)
    cli.add_argument('--aleatoire', type=Path)
    cli.add_argument('--cibles', nargs=2, type=Path, required=True)
    cli.add_argument('--destination', type=Path, default=HERE)
    args = cli.parse_args()
    normal, counts = read_run(args.normal)
    random, random_counts = read_run(args.aleatoire) if args.aleatoire else (None, None)
    historical = compare_historical(normal, random)
    targeted = [junit_cases(lot)[1] for lot in args.cibles]
    cases = []
    families = {}
    for key in sorted(normal.keys() | (random.keys() if random is not None else set())):
        n, r = normal.get(key), random.get(key) if random is not None else None
        case = n or r
        category = family(case.file)
        group = families.setdefault(category, {'normal': Counter(), 'aleatoire': Counter()})
        if n:
            group['normal'][n.status] += 1
        if r:
            group['aleatoire'][r.status] += 1
        cases.append({
            'identite_junit_sha256': case.id,
            'categorie': category,
            'fichier': case.file,
            'classe': case.suite,
            'normal': n.status if n else 'absent',
            'assertions_normal': n.assertions if n else '',
            'aleatoire': (r.status if r else 'absent') if random is not None else '',
            'assertions_aleatoire': r.assertions if r else '',
        })
    summary = {
        'normal': counts,
        'aleatoire': random_counts,
        'cibles': targeted,
        'historique': {
            'correspondances': dict(Counter(row['correspondance'] for row in historical)),
            'normal': dict(Counter(row['normal'] for row in historical)),
            'aleatoire': dict(Counter(row['aleatoire'] for row in historical)) if random is not None else None,
            'par_cause': {
                cause: {
                    mode: dict(Counter(row[mode] for row in historical if row['categorie'] == cause))
                    for mode in (('normal', 'aleatoire') if random is not None else ('normal',))
                }
                for cause in sorted({row['categorie'] for row in historical})
            },
        },
        'empreintes_sources': {
            'normal': source_fingerprint(args.normal / 'project'),
            'aleatoire': source_fingerprint(args.aleatoire / 'project') if args.aleatoire else None,
        },
        'memes_identites_normal_aleatoire': normal.keys() == random.keys() if random is not None else None,
        'categories': families,
    }
    args.destination.mkdir(parents=True, exist_ok=True)
    write_csv(args.destination / 'audit-tests-complet-198-resultats.csv', historical)
    write_csv(args.destination / 'audit-tests-complet-inventaire.csv', cases)
    (args.destination / 'audit-tests-complet-resultats.json').write_text(
        json.dumps(summary, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')


if __name__ == '__main__':
    main()
