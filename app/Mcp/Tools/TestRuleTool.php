<?php

/*
 * TestRuleTool.php
 * Copyright (c) 2026 james@firefly-iii.org
 *
 * This file is part of Firefly III (https://github.com/firefly-iii).
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace FireflyIII\Mcp\Tools;

use FireflyIII\Mcp\Support\RulePreview;
use FireflyIII\Mcp\Tools\Concerns\ProjectsTransactions;
use FireflyIII\Mcp\Tools\Concerns\SelectsRules;
use FireflyIII\Mcp\Tools\Concerns\ValidatesRuleInput;
use FireflyIII\Support\JsonApi\Enrichments\TransactionGroupEnrichment;
use FireflyIII\TransactionRules\Engine\RuleEngineInterface;
use FireflyIII\Transformers\TransactionGroupTransformer;
use FireflyIII\Models\Rule;
use FireflyIII\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use League\Fractal\Pagination\IlluminatePaginatorAdapter;
use League\Fractal\Resource\Collection as FractalCollection;

/**
 * Dry-run a rule (or the active rules of a group): which transactions would it act on, and what
 * would change? Mirrors the REST API's rules/{id}/test and rule-groups/{id}/test plus a
 * RulePreview of each match; nothing is changed.
 *
 * Compact rows carry `rules` (the ids that act on the row) and either `before` / `after` (only
 * the fields that change) or `unchanged: true`, plus `effects` for what the fields do not show
 * (refusals, created accounts, outcomes the preview cannot settle). `meta.count` counts every
 * match, `meta.changing` the ones with a definite change, `meta.uncertain` the others whose
 * outcome the preview cannot settle; `changing_only` pages through the changing ones alone.
 * `verbose=true` returns the plain JSON:API document.
 */
#[Description('Dry-run a rule or rule group: each matching transaction with the before/after values its actions would set, plus counts. Changes nothing.')]
#[IsReadOnly]
#[IsIdempotent]
final class TestRuleTool extends AbstractMcpTool
{
    use ProjectsTransactions {
        shape as private projectedShape;
    }
    use SelectsRules;
    use ValidatesRuleInput;

    /** @var array<int, array{rules: list<int>, before: array<string, mixed>, after: array<string, mixed>, effects: list<string>, uncertain: bool}> journal id => prediction */
    private array $preview = [];

    /** @var array<int, int> group id => its first journal id (compact single-split rows carry the group id only) */
    private array $groupJournals = [];

    public function handle(Request $request): Response
    {
        /** @var User $user */
        $user = auth()->user();
        [$page, $limit] = $this->pageAndLimit($request);
        $this->validateShapeArgs($request);
        $rules        = $this->selectedRules($user, $request);
        $operators    = $this->scopeOperators($request);
        $changingOnly = (bool) $request->get('changing_only', false);

        [$found, $groupRules] = $this->matches($user, $rules, $operators);
        $this->preview        = new RulePreview($user)->preview($found->all(), $groupRules);
        $count                = $found->count();
        foreach ($found as $group) {
            $first                                      = reset($group['transactions']);
            $this->groupJournals[(int) $group['id']] = (int) $first['transaction_journal_id'];
        }
        $changing             = $found->filter(fn(array $group): bool => $this->groupHas($group, static fn(array $prediction): bool => [] !== $prediction['after']));
        $uncertain            = $found->filter(fn(array $group): bool => $this->groupHas($group, static fn(array $prediction): bool => $prediction['uncertain']))->diffKeys($changing);
        $rows                 = $changingOnly ? $changing->values() : $found;

        $enrichment = new TransactionGroupEnrichment();
        $enrichment->setUser($user);
        $groups    = $enrichment->enrich($rows->slice(($page - 1) * $limit, $limit)->values());
        $paginator = new LengthAwarePaginator($groups, $rows->count(), $limit, $page);

        $resource = new FractalCollection($groups, app(TransactionGroupTransformer::class), 'transactions');
        $resource->setPaginator(new IlluminatePaginatorAdapter($paginator));
        $document                  = $this->jsonApiManager()->createData($resource)->toArray();
        $document['meta']['count'] = $count;
        if (!(bool) $request->get('verbose', false)) {
            $document['meta']['changing']  = $changing->count();
            $document['meta']['uncertain'] = $uncertain->count();
        }

        return $this->respondJsonApi($document, $request);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->ruleSelectionSchema($schema),
            ...$this->scopeSchema($schema),
            'changing_only' => $schema->boolean()->description('true = only the transactions the rule(s) would change.'),
            ...$this->pagingSchema($schema),
            ...$this->transactionOutputSchema($schema)
        ];
    }

    /**
     * Compact rows gain the preview; `compact=false` keeps the reduced document as is.
     *
     * @param array<string, mixed> $jsonApiDocument
     *
     * @return array<string, mixed>
     */
    protected function shape(array $jsonApiDocument, Request $request): array
    {
        $result = $this->projectedShape($jsonApiDocument, $request);
        if (!$this->wantsCompact($request) || !is_array($result['data'] ?? null)) {
            return $result;
        }
        $result['data'] = array_map(fn(array $row): array => $this->withPreview($row), $result['data']);

        return $result;
    }

    /**
     * Every match of every rule, in the engine's order (rule by rule, first match wins the
     * position), and which rules matched each group.
     *
     * @param Collection<int, Rule>       $rules
     * @param list<array<string, string>> $operators
     *
     * @return array{Collection<int, array<string, mixed>>, array<int, list<Rule>>}
     */
    private function matches(User $user, Collection $rules, array $operators): array
    {
        $found      = [];
        $groupRules = [];
        foreach ($rules as $rule) {
            $engine = app(RuleEngineInterface::class);
            $engine->setUser($user);
            $engine->setRules(new Collection([$rule]));
            foreach ($operators as $operator) {
                $engine->addOperator($operator);
            }
            foreach ($engine->find() as $group) {
                $groupId = (int) $group['id'];
                $found[$groupId] ??= $group;
                $groupRules[$groupId][] = $rule;
            }
        }

        return [new Collection(array_values($found)), $groupRules];
    }

    /**
     * @param array<string, mixed>                                                                                                        $group
     * @param callable(array{rules: list<int>, before: array<string, mixed>, after: array<string, mixed>, effects: list<string>, uncertain: bool}): bool $test
     */
    private function groupHas(array $group, callable $test): bool
    {
        foreach ($group['transactions'] ?? [] as $journal) {
            $prediction = $this->preview[(int) $journal['transaction_journal_id']] ?? null;
            if (null !== $prediction && $test($prediction)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row compact row: {id, ...} or a split group {group_id, splits}
     *
     * @return array<string, mixed>
     */
    private function withPreview(array $row): array
    {
        if (is_array($row['splits'] ?? null)) {
            $rules = [];
            foreach ($row['splits'] as $index => $split) {
                $prediction            = $this->preview[(int) ($split['journal_id'] ?? 0)] ?? null;
                $rules                 = [...$rules, ...$prediction['rules'] ?? []];
                $row['splits'][$index] = self::predicted($split, $prediction);
            }

            return [...$row, 'rules' => array_values(array_unique($rules))];
        }
        $prediction = $this->preview[(int) ($row['journal_id'] ?? $this->groupJournals[(int) ($row['id'] ?? 0)] ?? 0)] ?? null;

        return self::predicted([...$row, 'rules' => $prediction['rules'] ?? []], $prediction);
    }

    /**
     * A definite change shows before/after, an unsettled outcome only its effects, anything else
     * is `unchanged` (with the effects that explain why, such as a refused action).
     *
     * @param array<string, mixed>                                                                                                     $row
     * @param null|array{rules: list<int>, before: array<string, mixed>, after: array<string, mixed>, effects: list<string>, uncertain: bool} $prediction
     *
     * @return array<string, mixed>
     */
    private static function predicted(array $row, null|array $prediction): array
    {
        if (null === $prediction) {
            return [...$row, 'unchanged' => true];
        }
        if ([] === $prediction['after'] && !$prediction['uncertain']) {
            $row['unchanged'] = true;
        }
        if ([] !== $prediction['after']) {
            $row['before'] = $prediction['before'];
            $row['after']  = $prediction['after'];
        }
        if ([] !== $prediction['effects']) {
            $row['effects'] = $prediction['effects'];
        }

        return $row;
    }
}
