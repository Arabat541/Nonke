<?php

namespace App\Http\Controllers;

use App\Actions\Cash\ApproveRecurringExpense;
use App\Actions\Cash\SkipRecurringExpense;
use App\Enums\CashBucket;
use App\Enums\CashPlace;
use App\Enums\ExpenseRhythm;
use App\Exceptions\StockRuleViolation;
use App\Models\RecurringExpense;
use App\Models\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Dépenses récurrentes : déclarées par le patron (fiche boutique), approuvées ou ignorées depuis la caisse. */
class RecurringExpenseController extends Controller
{
    public function create(Shop $shop): View
    {
        return view('recurring-expenses.form', [
            'shop' => $shop,
            'expense' => new RecurringExpense(['rhythm' => ExpenseRhythm::Mensuel, 'approvable_by_manager' => true, 'active' => true, 'next_due_on' => today()]),
        ]);
    }

    public function store(Request $request, Shop $shop): RedirectResponse
    {
        RecurringExpense::create($this->validated($request) + ['shop_id' => $shop->id]);

        return redirect()->route('boutiques.edit', $shop)->with('status', 'Dépense récurrente ajoutée.');
    }

    public function edit(Shop $shop, int $expense): View
    {
        return view('recurring-expenses.form', ['shop' => $shop, 'expense' => $this->ofShop($shop, $expense)]);
    }

    public function update(Request $request, Shop $shop, int $expense): RedirectResponse
    {
        $this->ofShop($shop, $expense)->update($this->validated($request));

        return redirect()->route('boutiques.edit', $shop)->with('status', 'Dépense récurrente enregistrée.');
    }

    public function approveForm(Request $request, int $expense): View
    {
        $expense = RecurringExpense::findOrFail($expense);
        abort_unless(ApproveRecurringExpense::allowed($request->user(), $expense), 403);

        return view('recurring-expenses.approve', [
            'expense' => $expense,
            'places' => $request->user()->can('caisse.coffre') ? CashPlace::cases() : [CashPlace::Tiroir],
            'amountLocked' => ! $request->user()->isPatron(),
        ]);
    }

    public function approve(Request $request, ApproveRecurringExpense $action, int $expense): RedirectResponse
    {
        $expense = RecurringExpense::findOrFail($expense);
        abort_unless(ApproveRecurringExpense::allowed($request->user(), $expense), 403);

        $data = $request->validate([
            'place' => ['required', Rule::enum(CashPlace::class)],
            'bucket' => ['required', Rule::enum(CashBucket::class)],
            'amount' => ['required', 'integer', 'min:1'],
            'reference' => ['nullable', 'string', 'max:100'],
            'due_on' => ['required', 'date_format:Y-m-d'],
        ], [], ['place' => 'lieu', 'bucket' => 'moyen', 'amount' => 'montant', 'reference' => 'référence']);

        $this->run(fn () => $action->handle($request->user(), $expense, CashPlace::from($data['place']), CashBucket::from($data['bucket']), $data['amount'], $data['reference'] ?? null, $data['due_on']));

        return redirect()->route('caisse.index')->with('status', 'Dépense approuvée et enregistrée.');
    }

    public function skip(Request $request, SkipRecurringExpense $action, int $expense): RedirectResponse
    {
        $expense = RecurringExpense::findOrFail($expense);
        abort_unless(SkipRecurringExpense::allowed($request->user()), 403);

        $data = $request->validate(['note' => ['nullable', 'string', 'max:255'], 'due_on' => ['required', 'date_format:Y-m-d']], [], ['note' => 'note']);
        $this->run(fn () => $action->handle($request->user(), $expense, $data['note'] ?? null, $data['due_on']));

        return redirect()->route('caisse.index')->with('status', 'Échéance ignorée.');
    }

    /** Le patron peut consulter une boutique autre que celle qu'il a choisie : on ignore la portée de boutique. */
    private function ofShop(Shop $shop, int $id): RecurringExpense
    {
        return RecurringExpense::withoutGlobalScopes()->where('shop_id', $shop->id)->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:150'],
            'planned_amount' => ['required', 'integer', 'min:1'],
            'rhythm' => ['required', Rule::enum(ExpenseRhythm::class)],
            'next_due_on' => ['required', 'date'],
        ], [], ['label' => 'libellé', 'planned_amount' => 'montant prévu', 'rhythm' => 'rythme', 'next_due_on' => 'prochaine échéance']);

        return $data + [
            'approvable_by_manager' => $request->boolean('approvable_by_manager'),
            'active' => $request->boolean('active'),
        ];
    }

    private function run(callable $fn): void
    {
        try {
            $fn();
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }
    }
}
