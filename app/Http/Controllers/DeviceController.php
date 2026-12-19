<?php

namespace App\Http\Controllers;

use App\Actions\Stock\CorrectDevice;
use App\Actions\Stock\MarkDeviceFound;
use App\Actions\Stock\SetDevicePrice;
use App\Enums\DeviceCondition;
use App\Enums\DeviceStatus;
use App\Enums\SaleStatus;
use App\Exceptions\StockRuleViolation;
use App\Models\Device;
use App\Models\PhoneModel;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Support\StockHistory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DeviceController extends Controller
{
    public function show(Request $request, Device $device): View
    {
        $user = $request->user();

        return view('stock.device', [
            'device' => $device->load('phoneModel', 'shop'),
            'history' => StockHistory::forDevice($device, $user),
            'reservedBy' => $device->status === DeviceStatus::Reserve && $user->can('ventes.vendre')
                ? Sale::find(SaleItem::where('item_type', $device->getMorphClass())->where('item_id', $device->id)
                    ->whereHas('sale', fn ($q) => $q->whereIn('status', [SaleStatus::EnAttente, SaleStatus::Refusee, SaleStatus::AEncaisser]))->latest('id')->value('sale_id'))
                : null,
            'showCosts' => $user->can('marges.voir'),
            'canPrice' => SetDevicePrice::allowed($user, $device),
            'canCorrect' => CorrectDevice::allowed($user, $device),
            'canMarkFound' => MarkDeviceFound::allowed($user, $device),
        ]);
    }

    public function updatePrice(Request $request, Device $device, SetDevicePrice $action): RedirectResponse
    {
        abort_unless(SetDevicePrice::allowed($request->user(), $device), 403);

        $data = $request->validate(['sale_price' => ['required', 'integer', 'min:0', 'max:100000000']]);

        try {
            $action->handle($request->user(), $device, (int) $data['sale_price'], $request->boolean('confirm_below_cost'));
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('appareils.show', $device)->with('status', 'Prix de vente enregistré : '.fcfa($device->sale_price).'.');
    }

    public function edit(Request $request, Device $device): View
    {
        abort_unless(CorrectDevice::allowed($request->user(), $device), 403);

        return view('stock.device_edit', [
            'device' => $device,
            'models' => PhoneModel::orderBy('brand')->orderBy('name')->get(),
        ]);
    }

    public function update(Request $request, Device $device, CorrectDevice $action): RedirectResponse
    {
        abort_unless(CorrectDevice::allowed($request->user(), $device), 403);

        $data = $request->validate([
            'phone_model_id' => ['required', Rule::exists('phone_models', 'id')],
            'imei' => ['required', 'string', 'max:30'],
            'condition' => ['required', Rule::enum(DeviceCondition::class)],
            'acquisition_cost' => ['required', 'integer', 'min:0', 'max:100000000'],
            'storage' => ['nullable', 'string', 'max:30'],
            'color' => ['nullable', 'string', 'max:30'],
        ]);

        try {
            $action->handle($request->user(), $device, $data);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('appareils.show', $device)->with('status', 'Fiche corrigée.');
    }

    public function markFound(Request $request, Device $device, MarkDeviceFound $action): RedirectResponse
    {
        abort_unless($request->user()->isPatron(), 403);

        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], [], ['reason' => 'motif']);

        try {
            $action->handle($request->user(), $device, $data['reason']);
        } catch (StockRuleViolation $e) {
            throw ValidationException::withMessages($e->errors);
        }

        return redirect()->route('appareils.show', $device)->with('status', 'Appareil retrouvé : il est de nouveau en stock.');
    }
}
