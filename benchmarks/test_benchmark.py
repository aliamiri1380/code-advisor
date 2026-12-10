import unittest

from benchmark import github_position, gitlab_review, measures, score


class BenchmarkTest(unittest.TestCase):
    def test_legacy_positions_count_intervening_hunk_headers(self):
        patch = '@@ -3,2 +3,2 @@\n context\n-old\n+new\n@@ -10 +10 @@\n-before\n+after'
        self.assertEqual(('head', 4), github_position(patch, 3, '+new'))
        self.assertEqual(('base', 10), github_position(patch, 5, '-before'))
        self.assertEqual(('head', 10), github_position(patch, 6, '+after'))
        with self.assertRaises(ValueError):
            github_position(patch, 6, '+different')

    def test_duplicate_findings_do_not_recover_an_extra_issue(self):
        issues = {
            ('change', 'receipt'): {'severity': 'medium', 'unchanged_evidence': True},
            ('change', 'input'): {'severity': 'high', 'unchanged_evidence': False},
        }
        findings = [('change', 'receipt'), ('change', 'receipt'), ('change', None)]
        result = measures(findings, issues)
        self.assertEqual(2 / 3, result['actionable_precision'])
        self.assertEqual(0.5, result['recall'])
        self.assertEqual(1, result['duplicate_findings'])
        self.assertEqual(1, result['non_actionable_findings'])
        self.assertEqual(1, result['issues_with_unchanged_evidence'])
        self.assertEqual([{'case': 'change', 'issue': 'input', 'severity': 'high'}], result['high_severity_misses'])

    def test_gitlab_review_uses_notes_bound_to_the_archived_diff_version(self):
        case = {'id': 'change', 'origin': 'https://gitlab.example.test', 'repository': 'project/demo',
                'change': 9, 'review': 31, 'reviewer': 'review-bot', 'version': 12,
                'base': 'a' * 40, 'head': 'b' * 40, 'notes': [31]}
        version = {'id': 12, 'base_commit_sha': 'a' * 40, 'start_commit_sha': 'c' * 40, 'head_commit_sha': 'b' * 40}
        position = {'base_sha': 'a' * 40, 'start_sha': 'c' * 40, 'head_sha': 'b' * 40, 'old_path': 'receipt.php', 'old_line': 12}
        note = {'id': 31, 'type': 'DiffNote', 'author': {'username': 'review-bot'}, 'position': position,
                'created_at': '2026-01-12T19:00:00.000Z', 'body': 'The receipt no longer totals the order.'}
        data = gitlab_review(case, version, [{'notes': [note]}])
        self.assertEqual('https://gitlab.example.test/project/demo/-/merge_requests/9#note_31', data['review_url'])
        self.assertEqual(('receipt.php', 'base', 12), tuple(data['findings'][0][field] for field in ('path', 'side', 'line')))
        position['head_sha'] = 'd' * 40
        with self.assertRaisesRegex(ValueError, 'diff version'):
            gitlab_review(case, version, [{'notes': [note]}])

    def test_gitlab_public_discussion_keeps_the_original_anchor_after_a_push(self):
        case = {'id': 'change', 'origin': 'https://gitlab.com', 'repository': 'project/demo',
                'change': 9, 'review': 31, 'reviewer': 'review-bot', 'version': 12,
                'base': 'a' * 40, 'start': 'c' * 40, 'head': 'b' * 40, 'notes': [31]}
        original = {'base_sha': 'a' * 40, 'start_sha': 'c' * 40, 'head_sha': 'b' * 40,
                    'new_path': 'receipt.php', 'new_line': 12}
        version = {field: original[field] for field in ('base_sha', 'start_sha', 'head_sha')}
        version['id'] = 12
        note = {'id': '31', 'author': {'username': 'review-bot'}, 'created_at': '2026-01-12T19:00:00.000Z',
                'position': {**original, 'head_sha': 'd' * 40, 'new_line': 19},
                'note': '_Functional Correctness_ | _Minor_ | _Quick win_\n\nThe receipt no longer totals the order.\n\n'
                        '<details>Prompt for AI Agents</details>'}
        discussions = [
            {'notes': [{'id': 'f' * 40, 'type': 'StateNote', 'system': True}]},
            {'original_position': original, 'notes': [note]},
        ]
        result = gitlab_review(case, version, discussions)['findings'][0]
        self.assertEqual((12, 'The receipt no longer totals the order.'), (result['line'], result['text']))

        original['start_sha'] = 'e' * 40
        with self.assertRaisesRegex(ValueError, 'diff version'):
            gitlab_review(case, version, discussions)

    def test_score_requires_gold_issue_review_even_for_cases_without_candidates(self):
        key = {'cases': {'change': 'held-out'}, 'findings': {}}
        judgments = {'reviewer': 'Reviewer', 'reviewed_cases': [], 'issues': [], 'verdicts': []}
        with self.assertRaisesRegex(ValueError, 'Every case'):
            score(key, judgments)
        judgments['reviewed_cases'] = ['change']
        self.assertIsNone(score(key, judgments)['held-out']['codeadvisor']['recall'])


if __name__ == '__main__':
    unittest.main()
