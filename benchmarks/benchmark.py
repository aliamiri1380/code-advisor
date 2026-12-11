"""Normalize pinned public reviews, prepare blind packets, and score the judgments."""

import argparse
from datetime import datetime
import hashlib
import html
import json
import os
from pathlib import Path
import random
import re
import subprocess


ROOT = Path(__file__).resolve().parent
HUNK = re.compile(r'^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@')
TOOLS = ('codeadvisor', 'coderabbit')
SEVERITIES = ('critical', 'high', 'medium', 'low')
SPLITS = ('development', 'held-out')


def read_json(path):
    return json.loads(path.read_text(encoding='utf-8'))


def write_json(path, value):
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(value, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')


def github_position(patch, position, evidence):
    """Map GitHub's legacy file-relative position; verify the archived snippet."""
    old = new = 0
    for index, row in enumerate(patch.split('\n')):
        if header := HUNK.match(row):
            old, new = map(int, header.groups())
            continue
        sign = row[:1]
        if index == position and sign in ('-', '+', ' ') and row == evidence:
            return ('base', old) if sign == '-' else ('head', new)
        old += sign in ('-', ' ')
        new += sign in ('+', ' ')
    raise ValueError(f'Archived comment does not match patch position {position}')


def comment_text(text):
    text = re.split(r'<!-- ai-agent-prompt:start -->|<details>|^```', text, maxsplit=1, flags=re.M)[0]
    text = re.sub(r'<!--.*?-->|<picture>.*?</picture>', '', text, flags=re.S)
    paragraphs = html.unescape(text).strip().split('\n\n')
    if paragraphs and re.match(r'^\*\*\s*(?:Critical|Major|Minor|Trivial)\*\*\s*·', paragraphs[0]):
        paragraphs.pop(0)
    return '\n\n'.join(paragraphs).strip()


def git(repo, *args):
    env = dict(os.environ, GIT_CONFIG_NOSYSTEM='1', GIT_CONFIG_GLOBAL=os.devnull, GIT_NO_REPLACE_OBJECTS='1')
    return subprocess.run(['git', '-C', str(repo), *args], check=True, stdout=subprocess.PIPE, env=env).stdout


def github_review(case, archives):
    number = case['change']
    review = read_json(archives / f"{number}-{case['review']}.json")
    comparison = read_json(archives / f'{number}-compare.json')
    if (review['id'] != case['review'] or review['commit_id'] != case['head']
            or review['user']['login'] != 'coderabbitai[bot]' or comparison['merge_base_commit']['sha'] != case['base']):
        raise ValueError(f"Review, author or base SHA mismatch for {case['id']}")
    files = {file['filename']: file for file in comparison['files']}
    findings = []
    for note in sorted(read_json(archives / f'{number}-comments.json'), key=lambda item: item['id']):
        if note['pull_request_review_id'] != review['id'] or note['user']['login'] != review['user']['login']:
            continue
        if note['original_commit_id'] != case['head']:
            raise ValueError(f"Comment {note['id']} is anchored to a different snapshot")
        if note.get('original_line'):
            side = 'base' if note.get('side') == 'LEFT' else 'head'
            line = note['original_line']
        else:
            side, line = github_position(files[note['path']]['patch'], note['original_position'], note['diff_hunk'].split('\n')[-1])
        findings.append({'id': str(note['id']), 'kind': 'inline', 'url': note['html_url'],
                         'path': note['path'], 'side': side, 'line': line, 'text': comment_text(note['body'])})
    body = re.sub(r'^> ?', '', review['body'], flags=re.M)
    for position in case.get('body_locations', []):
        path, lines = position.rsplit(':', 1)
        start, _, end = lines.partition('-')
        marker = f'`{position}`\n'
        _, present, text = body.partition(marker)
        if not present or not comment_text(text):
            raise ValueError(f"Missing archived review-body finding at {position}")
        findings.append({'id': f'body:{position}', 'kind': 'outside-diff', 'url': review['html_url'], 'path': path,
                         'side': 'head', 'line': int(start), 'end_line': int(end or start), 'text': comment_text(text)})
    if any(not item['text'] for item in findings):
        raise ValueError(f"Empty archived comment in {case['id']}")
    return {
        'git_url': f"https://github.com/{case['repository']}.git", 'review_url': review['html_url'], 'history_cutoff': review['submitted_at'],
        'files': len(files), 'insertions': sum(file['additions'] for file in files.values()),
        'deletions': sum(file['deletions'] for file in files.values()), 'findings': findings,
    }


def gitlab_review(case, version, discussions):
    refs = {f'{name}_sha': version.get(f'{name}_commit_sha', version.get(f'{name}_sha'))
            for name in ('base', 'start', 'head')}
    expected = {'base_sha': case['base'], 'start_sha': case.get('start', refs['start_sha']), 'head_sha': case['head']}
    if version['id'] != case['version'] or not refs['start_sha'] or refs != expected:
        raise ValueError(f"Unexpected GitLab diff version for {case['id']}")
    selected = {str(note_id) for note_id in case['notes']}
    notes = {}
    for thread in discussions:
        for note in thread['notes']:
            note_id = str(note['id'])
            if note_id in selected:
                # GitLab may move the current anchor to a later diff after a push.
                position = thread.get('original_position') or note.get('position') or {}
                notes[note_id] = (note, position)
    if str(case['review']) not in selected or notes.keys() != selected:
        raise ValueError(f"Missing archived GitLab review notes for {case['id']}")

    project = f"{case['origin'].rstrip('/')}/{case['repository']}"
    mr = f"{project}/-/merge_requests/{case['change']}"
    findings = []
    for note_id, (note, position) in sorted(notes.items(), key=lambda item: int(item[0])):
        if (note.get('system') or note['author']['username'] != case['reviewer']
                or any(position.get(key) != sha for key, sha in refs.items())):
            raise ValueError(f'GitLab note {note_id} lacks the selected author or diff version')
        side = 'new' if position.get('new_line') else 'old'
        path, line = position.get(f'{side}_path'), position.get(f'{side}_line')
        body = note.get('body', note.get('note', ''))
        text = comment_text(re.sub(r'^_[^\n]+_ \| _[^\n]+_\n+', '', body, count=1, flags=re.M))
        if not path or not isinstance(line, int) or line < 1 or not text:
            raise ValueError(f'GitLab note {note_id} lacks a usable anchor or comment')
        findings.append({'id': note_id, 'kind': 'inline', 'url': f'{mr}#note_{note_id}', 'path': path,
                          'side': 'head' if side == 'new' else 'base', 'line': line, 'text': text})

    cutoff = min((note['created_at'] for note, _ in notes.values()), key=lambda value: datetime.fromisoformat(value.replace('Z', '+00:00')))
    return {'git_url': project + '.git', 'review_url': f"{mr}#note_{case['review']}", 'history_cutoff': cutoff, 'findings': findings}


def normalize(case, archives, repositories):
    forge = case.get('forge', 'github')
    base, head = case['base'], case['head']
    if not all(re.fullmatch(r'[a-f0-9]{40}|[a-f0-9]{64}', sha) for sha in (base, head)):
        raise ValueError(f"Use full commit IDs for {case['id']}")
    repo = repositories / (case.get('clone', case['repository'].split('/')[-1].lower()) + '.git')
    options = (f'--attr-source={head}', 'diff', '--no-ext-diff', '--no-textconv', '--no-color', '--no-renames', '--diff-algorithm=myers')
    patch = git(repo, *options, '--full-index', '--binary', '--unified=3', '--src-prefix=a/', '--dst-prefix=b/', base, head, '--')
    digest = hashlib.sha256(patch).hexdigest()
    if case.get('patch_sha256', digest) != digest:
        raise ValueError(f"Patch digest changed for {case['id']}")
    if forge == 'github':
        review = github_review(case, archives)
    elif forge == 'gitlab':
        prefix = archives / case['id']
        review = gitlab_review(case, read_json(prefix / 'version.json'), read_json(prefix / 'discussions.json'))
        rows = [row.split(b'\t', 2) for row in git(repo, *options, '--numstat', '-z', base, head, '--').split(b'\0') if row]
        review.update(files=len(rows), insertions=sum(int(row[0]) for row in rows if row[0].isdigit()),
                      deletions=sum(int(row[1]) for row in rows if row[1].isdigit()))
    else:
        raise ValueError(f'Unsupported benchmark forge: {forge}')
    if case.get('history_cutoff', review['history_cutoff']) != review['history_cutoff']:
        raise ValueError(f"Archived review time changed for {case['id']}")

    return {**case, 'forge': forge, 'patch_sha256': digest, **review}


def prepare(fixtures, runs, output, seed, split=None):
    public_cases = []
    candidates = []
    settings = None
    for path in sorted(fixtures.glob('*.json')):
        case = read_json(path)
        if split is not None and case['split'] != split:
            continue
        case_id = case['id']
        run = read_json(runs / path.name)
        if (case['base'], case['head']) != (run['base'], run['head']):
            raise ValueError(f'CodeAdvisor reviewed a different snapshot for {case_id}')
        context = run.get('context', {})
        benchmark = run.get('benchmark', {})
        if benchmark.get('history_sha256') or context.get('history_count', 0):
            raise ValueError(f'Keep the history replay for {case_id} separate from the primary comparison')
        run_settings = (run.get('versions'), benchmark or (run.get('model'), context.get('budget')))
        if settings is not None and run_settings != settings:
            raise ValueError(f'CodeAdvisor engine or model settings differ for {case_id}')
        settings = run_settings
        public_cases.append({field: case[field] for field in ('id', 'split', 'git_url', 'base', 'head', 'history_cutoff')})
        for finding in case['findings']:
            candidates.append(('coderabbit', case_id, finding))
        for number, finding in enumerate(run['findings'], 1):
            candidates.append(('codeadvisor', case_id, {
                'id': str(number), 'path': finding['path'], 'side': 'head', 'line': finding['line'],
                'text': f"{finding['title']}\n\n{finding['description']}",
            }))
    if not public_cases:
        raise ValueError('No normalized benchmark fixtures found')
    random.Random(seed).shuffle(candidates)
    public_findings = []
    key = {}
    for number, (tool, case, finding) in enumerate(candidates, 1):
        alias = f'finding-{number:03d}'
        text = re.sub(r'\b(?:coderabbit(?:ai)?|codeadvisor)\b', 'review bot', finding['text'], flags=re.I)
        public_findings.append({'id': alias, 'case': case, 'text': text, **{
            field: finding[field] for field in ('path', 'side', 'line', 'end_line') if field in finding
        }})
        key[alias] = {'tool': tool, 'case': case, 'id': finding['id']}
    write_json(output / 'packet.json', {'cases': public_cases, 'findings': public_findings})
    write_json(output / 'key.json', {'cases': {case['id']: case['split'] for case in public_cases}, 'findings': key})
    write_json(output / 'verdicts-template.json', {'reviewer': '', 'reviewed_cases': [], 'issues': [], 'verdicts': [
        {'finding': row['id'], 'issue': None, 'reason': '', 'cites_unchanged': False} for row in public_findings
    ]})


def measures(findings, issues):
    actionable = [item for item in findings if item[1] is not None]
    detected = set(actionable)
    missed = issues.keys() - detected
    return {
        'findings': len(findings), 'reference_issues': len(issues), 'distinct_issues_detected': len(detected),
        'actionable_precision': len(actionable) / len(findings) if findings else None,
        'recall': len(detected) / len(issues) if issues else None,
        'duplicate_findings': len(actionable) - len(detected), 'non_actionable_findings': len(findings) - len(actionable),
        'issues_with_unchanged_evidence': sum(issues[item]['unchanged_evidence'] for item in detected),
        'detected_by_severity': {severity: sum(issues[item]['severity'] == severity for item in detected) for severity in SEVERITIES},
        'high_severity_misses': [{'case': case, 'issue': issue, 'severity': issues[(case, issue)]['severity']}
                                 for case, issue in sorted(missed) if issues[(case, issue)]['severity'] in ('critical', 'high')],
    }


def score(key, judgments):
    cases = key['cases']
    if not judgments['reviewer'].strip():
        raise ValueError('Record the adjudicator in reviewer')
    reviewed_cases = judgments.get('reviewed_cases', [])
    if len(reviewed_cases) != len(cases) or set(reviewed_cases) != cases.keys():
        raise ValueError('Every case must be reviewed for reference issues before scoring')
    issues = {}
    for issue in judgments['issues']:
        identity = (issue['case'], issue['id'])
        if (identity in issues or issue['case'] not in cases or not issue['id'] or not issue['evidence'].strip()
                or issue['severity'] not in SEVERITIES or not isinstance(issue['unchanged_evidence'], bool)):
            raise ValueError(f'Invalid reference issue: {identity}')
        issues[identity] = issue
    verdicts = {}
    for row in judgments['verdicts']:
        alias = row['finding']
        if alias in verdicts or alias not in key['findings'] or not row['reason'].strip() or not isinstance(row['cites_unchanged'], bool):
            raise ValueError(f'Missing or invalid decision for {alias}')
        case = key['findings'][alias]['case']
        if row['issue'] is not None and (case, row['issue']) not in issues:
            raise ValueError(f'Unknown reference issue for {alias}')
        verdicts[alias] = row
    if verdicts.keys() != key['findings'].keys():
        raise ValueError('Every blinded finding must receive a verdict before scoring')
    report = {}
    for split in ['all', *sorted(set(cases.values()))]:
        eligible = {case for case, group in cases.items() if split in ('all', group)}
        gold = {identity: issue for identity, issue in issues.items() if identity[0] in eligible}
        report[split] = {}
        for tool in TOOLS:
            rows = [(item['case'], verdicts[alias]) for alias, item in key['findings'].items()
                    if item['tool'] == tool and item['case'] in eligible]
            report[split][tool] = measures([(case, row['issue']) for case, row in rows], gold)
            report[split][tool]['findings_citing_unchanged_code'] = sum(row['cites_unchanged'] and row['issue'] is not None for _, row in rows)
    return report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='command', required=True)
    normalize_args = commands.add_parser('normalize')
    normalize_args.add_argument('archives', type=Path)
    normalize_args.add_argument('repositories', type=Path)
    normalize_args.add_argument('fixtures', type=Path)
    normalize_args.add_argument('--manifest', type=Path, default=ROOT / 'cases.json')
    prepare_args = commands.add_parser('prepare')
    prepare_args.add_argument('fixtures', type=Path)
    prepare_args.add_argument('runs', type=Path)
    prepare_args.add_argument('output', type=Path)
    prepare_args.add_argument('--seed', type=int, default=32019)
    prepare_args.add_argument('--split', choices=SPLITS, help='Include only cases in the selected split')
    score_args = commands.add_parser('score')
    score_args.add_argument('key', type=Path)
    score_args.add_argument('verdicts', type=Path)
    args = parser.parse_args()
    try:
        if args.command == 'normalize':
            for case in read_json(args.manifest)['cases']:
                write_json(args.fixtures / (case['id'] + '.json'), normalize(case, args.archives, args.repositories))
        elif args.command == 'prepare':
            prepare(args.fixtures, args.runs, args.output, args.seed, args.split)
        else:
            print(json.dumps(score(read_json(args.key), read_json(args.verdicts)), indent=2))
    except (KeyError, ValueError, OSError, subprocess.CalledProcessError) as error:
        parser.exit(1, f'{error}\n')


if __name__ == '__main__':
    main()
