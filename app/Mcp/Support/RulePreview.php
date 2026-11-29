<?php

/*
 * RulePreview.php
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

namespace FireflyIII\Mcp\Support;

use FireflyIII\Enums\AccountTypeEnum;
use FireflyIII\Enums\TransactionTypeEnum;
use FireflyIII\Models\Rule;
use FireflyIII\Models\RuleAction;
use FireflyIII\Models\TransactionJournal;
use FireflyIII\Repositories\Account\AccountRepositoryInterface;
use FireflyIII\User;

/**
 * Predicts, without writing anything, what a rule's actions would change on the journals it
 * matches: the before/after values test-rule shows.
 *
 * The actions are replayed in memory in the engine's order (rules in order; actions by `order`,
 * inactive ones skipped; an action with `stop_processing` that changes something stops the rest
 * of that rule's actions, as SearchRuleEngine::processRuleAction does). Values go through
 * RuleAction::getValue(), so expressions resolve as they would on apply. Account actions follow
 * the engine's lookups (account by name among the types the transaction type allows, refused when
 * missing or equal to the other side, expense/revenue accounts created when missing), so setting
 * the account a transaction already has is a no-op. Refusals and created accounts are listed in
 * `effects`; outcomes the preview cannot know for certain (piggy bank updates, conversions that
 * validation may refuse, actions this version does not model) are listed there too and mark the
 * prediction `uncertain` rather than being guessed.
 */
final class RulePreview
{
    private const string CASH_ACCOUNT = 'Cash account';

    /** internal account-id keys of the state => the visible field they belong to */
    private const array ACCOUNT_IDS = ['source_id' => 'source', 'destination_id' => 'destination'];

    /** @var array<string, null|array{id: int, name: string}> types + name => account */
    private array $accounts = [];

    private null|AccountRepositoryInterface $repository = null;

    /** @var array<string, bool> budget name => exists */
    private array $budgets = [];

    /** @var array<string, bool> bill name => exists */
    private array $bills = [];

    public function __construct(private readonly User $user) {}

    /**
     * @param list<array<string, mixed>>     $groups     collector groups the rules matched
     * @param array<int, list<Rule>>         $groupRules group id => the rules (in order) that matched it
     *
     * @return array<int, array{rules: list<int>, before: array<string, mixed>, after: array<string, mixed>, effects: list<string>, uncertain: bool}> journal id => prediction
     */
    public function preview(array $groups, array $groupRules): array
    {
        $contexts = [];
        foreach ($groups as $group) {
            foreach ($group['transactions'] ?? [] as $journal) {
                $contexts[(int) $journal['transaction_journal_id']] = ['group' => (int) $group['id'], 'journal' => $journal, 'splits' => count($group['transactions'])];
            }
        }
        $journals = TransactionJournal::query()
            ->with(['transactionType', 'categories', 'budgets', 'bill', 'tags', 'notes', 'transactions.account'])
            ->whereIn('id', array_keys($contexts))
            ->get()
            ->keyBy('id');

        $result = [];
        foreach ($contexts as $journalId => $context) {
            /** @var null|TransactionJournal $model */
            $model = $journals->get($journalId);
            if (null === $model) {
                continue;
            }
            $before  = $this->state($model);
            $after   = $before;
            $effects = [];
            $rules   = [];
            foreach ($groupRules[$context['group']] ?? [] as $rule) {
                $rules[] = (int) $rule->id;
                $journal = [...$context['journal'], 'notes' => (string) ($before['notes'] ?? '')];
                [$after, $effects] = $this->applyRule($rule, $journal, $after, $effects, $context['splits']);
            }
            $changed = array_keys(array_filter($after, static fn(mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH));
            // an account change shows as its name (a different account may share the name)
            foreach (self::ACCOUNT_IDS as $idKey => $nameKey) {
                if (in_array($idKey, $changed, true)) {
                    $changed[] = $nameKey;
                }
            }
            $changed            = array_diff(array_unique($changed), ['uncertain', ...array_keys(self::ACCOUNT_IDS)]);
            $result[$journalId] = [
                'rules'     => $rules,
                'before'    => array_intersect_key($before, array_flip($changed)),
                'after'     => array_intersect_key($after, array_flip($changed)),
                'effects'   => array_values(array_unique($effects)),
                'uncertain' => $after['uncertain']
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $journal collector journal (expression context)
     * @param array<string, mixed> $state   predicted state so far
     * @param list<string>         $effects effects so far
     *
     * @return array{array<string, mixed>, list<string>} the state and effects after this rule
     */
    private function applyRule(Rule $rule, array $journal, array $state, array $effects, int $splits): array
    {
        $actions = $rule->ruleActions()->orderBy('order', 'ASC')->get();

        /** @var RuleAction $action */
        foreach ($actions as $action) {
            if (false === $action->active) {
                continue;
            }
            if (true === ($state['deleted'] ?? false)) {
                break;
            }
            $previous           = $state;
            [$state, $effects] = $this->applyAction($action, $journal, $state, $effects, $splits);
            if (true === $action->stop_processing && $previous !== $state) {
                break;
            }
        }

        return [$state, $effects];
    }

    /**
     * @param array<string, mixed> $journal
     * @param array<string, mixed> $state
     * @param list<string>         $effects
     *
     * @return array{array<string, mixed>, list<string>}
     */
    private function applyAction(RuleAction $action, array $journal, array $state, array $effects, int $splits): array
    {
        $type       = (string) $action->action_type;
        $value      = fn(): string => $action->getValue([...$journal, 'description' => $state['description'], 'notes' => (string) ($state['notes'] ?? '')]);
        $withdrawal = TransactionTypeEnum::WITHDRAWAL->value === $state['type'];

        switch ($type) {
            case 'set_category':
                $name              = trim($value());
                $state['category'] = '' === $name ? $state['category'] : $name;

                break;

            case 'clear_category':
                $state['category'] = null;

                break;

            case 'set_budget':
                $name = $value();
                if (!$withdrawal) {
                    $effects[] = sprintf('set_budget "%s" is refused: only withdrawals have a budget', $name);

                    break;
                }
                if (!$this->budgetExists($name)) {
                    $effects[] = sprintf('set_budget "%s" is refused: no such budget', $name);

                    break;
                }
                $state['budget'] = $name;

                break;

            case 'clear_budget':
                $state['budget'] = null;

                break;

            case 'link_to_bill':
                $name = $value();
                if (!$withdrawal || !$this->billExists($name)) {
                    $effects[] = sprintf('link_to_bill "%s" is refused: needs a withdrawal and an existing bill', $name);

                    break;
                }
                $state['bill'] = $name;

                break;

            case 'add_tag':
                $state['tags'] = self::sortedTags([...$state['tags'], $value()]);

                break;

            case 'remove_tag':
                $name          = $value();
                $state['tags'] = array_values(array_filter($state['tags'], static fn(string $tag): bool => $tag !== $name));

                break;

            case 'remove_all_tags':
                $state['tags'] = [];

                break;

            case 'set_description':
                $state['description'] = $value();

                break;

            case 'append_description':
                $state['description'] = sprintf('%s %s', $state['description'], $value());

                break;

            case 'prepend_description':
                $state['description'] = sprintf('%s%s', $value(), $state['description']);

                break;

            case 'set_notes':
                $state['notes'] = self::nullIfEmpty($value());

                break;

            case 'append_notes':
                $state['notes'] = self::nullIfEmpty(sprintf('%s%s', (string) $state['notes'], $value()));

                break;

            case 'prepend_notes':
                $state['notes'] = self::nullIfEmpty(sprintf('%s%s', $value(), (string) $state['notes']));

                break;

            case 'clear_notes':
                $state['notes'] = null;

                break;

            case 'set_source_account':
                [$state, $effects] = $this->setAccount('source', $value(), $state, $effects);

                break;

            case 'set_destination_account':
                [$state, $effects] = $this->setAccount('destination', $value(), $state, $effects);

                break;

            case 'set_source_to_cash':
                if (TransactionTypeEnum::DEPOSIT->value === $state['type']) {
                    [$state, $effects] = $this->setCash('source', 'destination', $type, $state, $effects);
                }

                break;

            case 'set_destination_to_cash':
                if ($withdrawal) {
                    [$state, $effects] = $this->setCash('destination', 'source', $type, $state, $effects);
                }

                break;

            case 'switch_accounts':
                if (TransactionTypeEnum::TRANSFER->value === $state['type'] && 1 === $splits) {
                    [$state['source'], $state['destination']]       = [$state['destination'], $state['source']];
                    [$state['source_id'], $state['destination_id']] = [$state['destination_id'], $state['source_id']];
                }

                break;

            case 'set_amount':
                $amount = $value();
                if (1 === $splits && is_numeric($amount) && 0 !== bccomp($amount, '0')) {
                    $state['amount'] = TransactionProjector::trimAmount(ltrim($amount, '-'));
                }

                break;

            case 'convert_withdrawal':
            case 'convert_deposit':
            case 'convert_transfer':
                $target = match ($type) {
                    'convert_withdrawal' => TransactionTypeEnum::WITHDRAWAL->value,
                    'convert_deposit'    => TransactionTypeEnum::DEPOSIT->value,
                    default              => TransactionTypeEnum::TRANSFER->value
                };
                if ($target !== $state['type']) {
                    $state['type']      = $target;
                    $state['uncertain'] = true;
                    $effects[]          = sprintf('%s also replaces an account with "%s" and may be refused', $type, $value());
                }

                break;

            case 'update_piggy':
                $state['uncertain'] = true;
                $effects[]          = sprintf('update_piggy adds or removes the amount on piggy bank "%s"', $value());

                break;

            case 'delete_transaction':
                $state['deleted'] = true;

                break;

            default:
                $state['uncertain'] = true;
                $effects[]          = sprintf('%s is not previewed', $type);
        }

        return [$state, $effects];
    }

    /**
     * Current values of the fields rule actions can change.
     *
     * @return array<string, mixed>
     */
    private function state(TransactionJournal $journal): array
    {
        $source      = $journal->transactions->first(static fn($transaction): bool => -1 === bccomp((string) $transaction->amount, '0'));
        $destination = $journal->transactions->first(static fn($transaction): bool => 1 === bccomp((string) $transaction->amount, '0'));
        $note        = $journal->notes->first();

        return [
            'description' => (string) $journal->description,
            'type'        => (string) $journal->transactionType->type,
            'amount'      => TransactionProjector::trimAmount(null === $destination ? null : (string) $destination->amount),
            'source'         => $source?->account?->name,
            'source_id'      => null === $source?->account ? null : (int) $source->account->id,
            'destination'    => $destination?->account?->name,
            'destination_id' => null === $destination?->account ? null : (int) $destination->account->id,
            'category'    => $journal->categories->first()?->name,
            'budget'      => $journal->budgets->first()?->name,
            'bill'        => $journal->bill?->name,
            'tags'        => self::sortedTags($journal->tags->pluck('tag')->all()),
            'notes'       => self::nullIfEmpty((string) $note?->text),
            'deleted'     => false,
            'uncertain'   => false
        ];
    }

    /**
     * set_source_account / set_destination_account as SetSourceAccount / SetDestinationAccount
     * decide it: the named account among the types the transaction type allows; a missing one is
     * created (expense for a withdrawal's destination, revenue for a deposit's source) or refused;
     * the other side's account is refused.
     *
     * @param 'destination'|'source' $side
     * @param array<string, mixed>   $state
     * @param list<string>           $effects
     *
     * @return array{array<string, mixed>, list<string>}
     */
    private function setAccount(string $side, string $name, array $state, array $effects): array
    {
        $action   = sprintf('set_%s_account "%s"', $side, $name);
        $other    = 'source' === $side ? 'destination' : 'source';
        $type     = (string) $state['type'];
        $creates  = 'source' === $side ? TransactionTypeEnum::DEPOSIT->value : TransactionTypeEnum::WITHDRAWAL->value;
        $mustFind = 'source' === $side
            ? [TransactionTypeEnum::WITHDRAWAL->value, TransactionTypeEnum::TRANSFER->value]
            : [TransactionTypeEnum::DEPOSIT->value, TransactionTypeEnum::TRANSFER->value];
        $allowed  = config(sprintf('firefly.expected_source_types.%s.%s', $side, $type));
        $account  = $this->account($name, is_array($allowed) ? $allowed : []);

        if (null === $account && in_array($type, $mustFind, true)) {
            $effects[] = sprintf('%s is refused: no asset or liability account has that name', $action);

            return [$state, $effects];
        }
        if (null === $state[$other.'_id']) {
            $effects[] = sprintf('%s is refused: the %s account is missing', $action, $other);

            return [$state, $effects];
        }
        if (null !== $account && $account['id'] === $state[$other.'_id']) {
            $effects[] = sprintf('%s is refused: it is already the %s account', $action, $other);

            return [$state, $effects];
        }
        if (null === $account && $creates === $type) {
            $effects[]          = sprintf('%s creates %s account "%s"', $action, 'source' === $side ? 'revenue' : 'expense', $name);
            $state[$side]       = $name;
            $state[$side.'_id'] = sprintf('new:%s', $name);

            return [$state, $effects];
        }
        if (null === $account) {
            $effects[] = sprintf('%s is refused: no such account for a %s', $action, strtolower($type));

            return [$state, $effects];
        }
        $state[$side]       = $account['name'];
        $state[$side.'_id'] = $account['id'];

        return [$state, $effects];
    }

    /**
     * set_source_to_cash / set_destination_to_cash: the cash account (created when missing),
     * refused when it is already the other side's account.
     *
     * @param 'destination'|'source' $side
     * @param array<string, mixed>   $state
     * @param list<string>           $effects
     *
     * @return array{array<string, mixed>, list<string>}
     */
    private function setCash(string $side, string $other, string $action, array $state, array $effects): array
    {
        $cash = $this->account(self::CASH_ACCOUNT, [AccountTypeEnum::CASH->value]) ?? ['id' => 'new:'.self::CASH_ACCOUNT, 'name' => self::CASH_ACCOUNT];
        if (null === $state[$other.'_id'] || $cash['id'] === $state[$other.'_id']) {
            $effects[] = sprintf('%s is refused: the %s account is missing or already the cash account', $action, $other);

            return [$state, $effects];
        }
        $state[$side]       = $cash['name'];
        $state[$side.'_id'] = $cash['id'];

        return [$state, $effects];
    }

    /**
     * @param list<string> $types
     *
     * @return null|array{id: int, name: string}
     */
    private function account(string $name, array $types): null|array
    {
        $key = sprintf('%s|%s', implode(',', $types), $name);
        if (!array_key_exists($key, $this->accounts)) {
            if (null === $this->repository) {
                $this->repository = app(AccountRepositoryInterface::class);
                $this->repository->setUser($this->user);
            }
            $account              = $this->repository->findByName($name, $types);
            $this->accounts[$key] = null === $account ? null : ['id' => (int) $account->id, 'name' => (string) $account->name];
        }

        return $this->accounts[$key];
    }

    private function budgetExists(string $name): bool
    {
        return $this->budgets[$name] ??= $this->user->budgets()->where('name', $name)->exists();
    }

    private function billExists(string $name): bool
    {
        return $this->bills[$name] ??= $this->user->bills()->where('name', $name)->exists();
    }

    /**
     * @param array<mixed> $tags
     *
     * @return list<string>
     */
    private static function sortedTags(array $tags): array
    {
        $tags = array_values(array_unique(array_filter(array_map(strval(...), $tags), static fn(string $tag): bool => '' !== $tag)));
        sort($tags);

        return $tags;
    }

    private static function nullIfEmpty(string $value): null|string
    {
        return '' === $value ? null : $value;
    }
}
