<?php

namespace VentureDrake\LaravelCrm\Http\Controllers;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use VentureDrake\LaravelCrm\Exceptions\XeroPushFailed;
use VentureDrake\LaravelCrm\Http\Controllers\Concerns\ServesPdfDocuments;
use VentureDrake\LaravelCrm\Http\Requests\StorePurchaseOrderRequest;
use VentureDrake\LaravelCrm\Http\Requests\UpdatePurchaseOrderRequest;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Services\OrganizationService;
use VentureDrake\LaravelCrm\Services\PersonService;
use VentureDrake\LaravelCrm\Services\PurchaseOrderService;
use VentureDrake\LaravelCrm\Services\SettingService;
use VentureDrake\LaravelCrm\Support\PdfContactDetails;
use VentureDrake\LaravelCrm\Support\PdfLogo;
use VentureDrake\LaravelCrm\Support\PdfTemplateRegistry;

class PurchaseOrderController extends Controller
{
    use ServesPdfDocuments;

    /**
     * @var SettingService
     */
    private $settingService;

    /**
     * @var PersonService
     */
    private $personService;

    /**
     * @var OrganizationService
     */
    private $organizationService;

    /**
     * @var PurchaseOrderService
     */
    private $purchaseOrderService;

    public function __construct(SettingService $settingService, PersonService $personService, OrganizationService $organizationService, PurchaseOrderService $purchaseOrderService)
    {
        $this->settingService = $settingService;
        $this->personService = $personService;
        $this->organizationService = $organizationService;
        $this->purchaseOrderService = $purchaseOrderService;
    }

    /**
     * Display a listing of the resource.
     *
     * @return Response
     */
    public function index(Request $request)
    {
        return view('laravel-crm::purchase-orders.index');
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return Response
     */
    public function create(Request $request)
    {
        switch ($request->model) {
            case 'organization':
                $fromModel = Organization::find($request->id);

                break;

            case 'person':
                $fromModel = Person::find($request->id);

                break;

            case 'order':
                $fromModel = Order::find($request->id);

                break;
        }

        return view('laravel-crm::purchase-orders.create', [
            'fromModelType' => $request->model,
            'fromModelId' => $request->id,
            'stage' => $request->stage ?? null,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  Request  $request
     * @return Response
     */
    public function store(StorePurchaseOrderRequest $request)
    {
        // One transaction, so a purchase order Xero refuses leaves no
        // contact behind that was made for it here.
        try {
            DB::transaction(function () use ($request) {
                if ($request->person_name && ! $request->person_id) {
                    $person = $this->personService->createFromRelated($request);
                } elseif ($request->person_id) {
                    $person = Person::find($request->person_id);
                }

                if ($request->organization_name && ! $request->organization_id) {
                    $organization = $this->organizationService->createFromRelated($request);
                } elseif ($request->organization_id) {
                    $organization = Organization::find($request->organization_id);
                }

                $this->purchaseOrderService->create($request, $person ?? null, $organization ?? null);
            });
        } catch (XeroPushFailed $e) {
            return back()->withInput()->withErrors(['xero' => $e->getMessage()]);
        }

        // Saved, but not in Xero (`laravel-crm.xero.require_push` is off).
        if ($warning = $this->purchaseOrderService->xeroPushWarning()) {
            flash()->warning($warning);
        } else {
            flash()->success(ucfirst(trans('laravel-crm::lang.purchase_order_created')));
        }

        if ($request->action == 'create_and_add_another') {
            return redirect(route('laravel-crm.purchase-orders.create', ['model' => 'order', 'id' => $request->order]));
        }

        return redirect(route('laravel-crm.purchase-orders.index'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  Request  $request
     * @return Response
     */
    public function storeMultiple(StorePurchaseOrderRequest $request)
    {
        $purchaseOrders = [];
        $warnings = [];

        foreach ($request->purchaseOrderLines as $purchaseOrderLine) {
            if ($purchaseOrderLine['organization_id']) {
                $purchaseOrders[$purchaseOrderLine['organization_id']]['order_id'] = $request->order_id;
                $purchaseOrders[$purchaseOrderLine['organization_id']]['organization_id'] = $purchaseOrderLine['organization_id'];
                $purchaseOrders[$purchaseOrderLine['organization_id']]['reference'] = $request->reference;
                $purchaseOrders[$purchaseOrderLine['organization_id']]['currency'] = $request->currency;
                $purchaseOrders[$purchaseOrderLine['organization_id']]['issue_date'] = $request->issue_date;
                $purchaseOrders[$purchaseOrderLine['organization_id']]['delivery_date'] = $request->delivery_date;
                $purchaseOrders[$purchaseOrderLine['organization_id']]['delivery_type'] = $request->delivery_type;
                $purchaseOrders[$purchaseOrderLine['organization_id']]['delivery_instructions'] = $request->delivery_instructions;
                $purchaseOrders[$purchaseOrderLine['organization_id']]['purchaseOrderLines'][] = $purchaseOrderLine;
            }
        }

        foreach ($purchaseOrders as $organizationId => $purchaseOrder) {
            $purchaseOrderRequest = Request::create(url(route('laravel-crm.purchase-orders.create')), 'POST', $purchaseOrder);

            if ($organization = Organization::find($purchaseOrderRequest->organization_id)) {
                // One transaction per purchase order: each is saved only
                // if Xero accepts it, and the first one refused stops the run.
                try {
                    DB::transaction(fn () => $this->purchaseOrderService->create($purchaseOrderRequest, $person ?? null, $organization));
                } catch (XeroPushFailed $e) {
                    return back()->withInput()->withErrors(['xero' => $e->getMessage()]);
                }

                if ($warning = $this->purchaseOrderService->xeroPushWarning()) {
                    $warnings[] = $warning;
                }
            }

            sleep(1);
        }

        if ($warnings) {
            foreach ($warnings as $warning) {
                flash()->warning($warning);
            }
        } else {
            flash()->success(ucfirst(trans('laravel-crm::lang.purchase_orders_created')));
        }

        return redirect(route('laravel-crm.purchase-orders.index'));
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function show(PurchaseOrder $purchaseOrder)
    {
        if ($purchaseOrder->person) {
            $email = $purchaseOrder->person->getPrimaryEmail();
            $phone = $purchaseOrder->person->getPrimaryPhone();
            $address = $purchaseOrder->person->getPrimaryAddress();
        }

        if ($purchaseOrder->organization) {
            $organization_address = $purchaseOrder->organization->getPrimaryAddress();
        }

        $related = $this->settingService->get('team');

        if ($purchaseOrder->address) {
            $deliveryAddress = $purchaseOrder->address;
        }

        return view('laravel-crm::purchase-orders.show', [
            'purchaseOrder' => $purchaseOrder,
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function edit(PurchaseOrder $purchaseOrder)
    {
        return view('laravel-crm::purchase-orders.edit', [
            'purchaseOrder' => $purchaseOrder,
        ]);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  Request  $request
     * @param  int  $id
     * @return Response
     */
    public function update(UpdatePurchaseOrderRequest $request, PurchaseOrder $purchaseOrder)
    {
        if ($request->person_name && ! $request->person_id) {
            $person = $this->personService->createFromRelated($request);
        } elseif ($request->person_id) {
            $person = Person::find($request->person_id);
        }

        if ($request->organization_name && ! $request->organization_id) {
            $organization = $this->organizationService->createFromRelated($request);
        } elseif ($request->organization_id) {
            $organization = Organization::find($request->organization_id);
        }

        $purchaseOrder = $this->purchaseOrderService->update($request, $purchaseOrder, $person ?? null, $organization ?? null);

        flash()->success(ucfirst(trans('laravel-crm::lang.purchase_order_updated')));

        return redirect(route('laravel-crm.purchase-orders.show', $purchaseOrder));
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return Response
     */
    public function destroy(PurchaseOrder $purchaseOrder)
    {
        $purchaseOrder->delete();

        flash()->success(ucfirst(trans('laravel-crm::lang.purchase_order_deleted')));

        return redirect(route('laravel-crm.purchase-orders.index'));
    }

    public function search(Request $request)
    {
        $searchValue = PurchaseOrder::searchValue($request);

        if (! $searchValue || trim($searchValue) == '') {
            return redirect(route('laravel-crm.purchase-orders.index'));
        }

        $params = PurchaseOrder::filters($request, 'search');

        $purchaseOrders = PurchaseOrder::filter($params)
            ->select(
                config('laravel-crm.db_table_prefix').'purchase_orders.*',
                config('laravel-crm.db_table_prefix').'people.first_name',
                config('laravel-crm.db_table_prefix').'people.middle_name',
                config('laravel-crm.db_table_prefix').'people.last_name',
                config('laravel-crm.db_table_prefix').'people.maiden_name',
                config('laravel-crm.db_table_prefix').'organizations.name'
            )
            ->leftJoin(config('laravel-crm.db_table_prefix').'people', config('laravel-crm.db_table_prefix').'purchase_orders.person_id', '=', config('laravel-crm.db_table_prefix').'people.id')
            ->leftJoin(config('laravel-crm.db_table_prefix').'organizations', config('laravel-crm.db_table_prefix').'purchase_orders.organization_id', '=', config('laravel-crm.db_table_prefix').'organizations.id')
            ->latest()
            ->get()
            ->filter(function ($record) use ($searchValue) {
                foreach ($record->getSearchable() as $field) {
                    if (Str::contains($field, '.')) {
                        $field = explode('.', $field);

                        if (config('laravel-crm.encrypt_db_fields')) {
                            try {
                                $relatedField = decrypt($record->{$field[1]});
                            } catch (DecryptException $e) {
                                $relatedField = $record->{$field[1]};
                            }
                        } else {
                            $relatedField = $record->{$field[1]};
                        }

                        if ($record->{$field[1]} && $relatedField) {
                            if (Str::contains(strtolower($relatedField), strtolower($searchValue))) {
                                return $record;
                            }
                        }
                    } elseif ($record->{$field}) {
                        if (Str::contains(strtolower($record->{$field}), strtolower($searchValue))) {
                            return $record;
                        }
                    }
                }
            });

        return view('laravel-crm::purchase-orders.index', [
            'purchaseOrders' => $purchaseOrders,
            'searchValue' => $searchValue ?? null,
        ]);
    }

    public function download(PurchaseOrder $purchaseOrder)
    {
        return $this->pdfResponse($this->buildPdf($purchaseOrder)->output(), $this->pdfFilename($purchaseOrder));
    }

    /**
     * The same document as download(), served inline so a browser (or the
     * pdf.js preview drawer) renders it in place rather than saving it.
     */
    public function preview(PurchaseOrder $purchaseOrder)
    {
        return $this->pdfResponse(
            $this->buildPdf($purchaseOrder)->output(),
            $this->pdfFilename($purchaseOrder),
            HeaderUtils::DISPOSITION_INLINE
        );
    }

    /**
     * Sole loadView() call site for purchase orders — download() and
     * preview() must share it. PdfViewDataContractTest statically asserts
     * exactly one per controller, and a second copy would drift from this one.
     *
     * @return \Barryvdh\DomPDF\PDF
     */
    protected function buildPdf(PurchaseOrder $purchaseOrder)
    {
        if ($purchaseOrder->person) {
            $email = $purchaseOrder->person->getPrimaryEmail();
            $phone = $purchaseOrder->person->getPrimaryPhone();
            $address = $purchaseOrder->person->getPrimaryAddress();
        }

        if ($purchaseOrder->organization) {
            $organization_address = $purchaseOrder->organization->getPrimaryAddress();
        }

        return Pdf::setOption([
            'fontDir' => public_path('vendor/laravel-crm/fonts'),
        ])
            ->loadView(PdfTemplateRegistry::viewForModel('purchase-order', $purchaseOrder), [
                'purchaseOrder' => $purchaseOrder,
                'dateFormat' => app('laravel-crm.settings')->get('date_format', config('laravel-crm.date_format')),
                'taxName' => app('laravel-crm.settings')->get('tax_name', 'Tax'),
                'contactDetails' => PdfContactDetails::for('purchase-order'),
                'email' => $email ?? null,
                'phone' => $phone ?? null,
                'address' => $address ?? null,
                'organization_address' => $organization_address ?? null,
                'fromName' => app('laravel-crm.settings')->get('organization_name', null),
                'logo' => PdfLogo::fromSettings(),
            ]);
    }

    protected function pdfFilename(PurchaseOrder $purchaseOrder): string
    {
        return 'purchase-order-'.strtolower($purchaseOrder->xeroPurchaseOrder->number ?? $purchaseOrder->purchase_order_id).'.pdf';
    }
}
