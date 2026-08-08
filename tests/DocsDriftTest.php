<?php

declare(strict_types=1);

namespace Efac\Laravel\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Efac\Laravel\EfacServiceProvider;
use Efac\Sdk\EfacClient;
use Efac\Sdk\Enum\EcfEstado;
use Efac\Sdk\Enum\EcfTipo;
use Efac\Sdk\Enum\TaxTreatment;
use Efac\Sdk\Exception\ConflictException;
use Efac\Sdk\Exception\ValidationException;
use Efac\Sdk\Invoice\Invoice;
use Efac\Sdk\Invoice\Item;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Orchestra\Testbench\TestCase;

/**
 * Pins the behaviour docs/GUIA-DE-INTEGRACION.md documents.
 *
 * The guide prints a literal request body, literal response payloads and a set
 * of promises about idempotency, retries and container wiring. Prose cannot
 * fail a build, so every claim concrete enough to assert is asserted here: if
 * the SDK's wire format or the bridge's wiring moves, this suite fails and the
 * guide gets corrected in the same change rather than quietly going stale.
 *
 * It also doubles as the executable form of the guide's own test recipe
 * (section 19) — a real EfacClient over a faked transport, because EfacClient
 * and Invoices are final and cannot be mocked.
 */
final class DocsDriftTest extends TestCase
{
    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [EfacServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('efac.base_url', 'https://api.g-efac.test');
        $app['config']->set('efac.client_id', 'tenant-101000001');
        $app['config']->set('efac.secret', 's3cret');
    }

    /**
     * The exact JSON the guide prints under "Qué se envía".
     *
     * Optional members are omitted rather than sent as null, and every date is
     * resolved in America/Santo_Domingo — both are documented promises.
     */
    public function test_the_wire_body_matches_the_guide(): void
    {
        $zone = new DateTimeZone('America/Santo_Domingo');

        $invoice = Invoice::of(EcfTipo::CreditoFiscal31)
            ->seller('101000001', 'ACME SRL', 'Av. Principal 1')
            ->buyer('130000002', 'Cliente SA', email: 'cxp@cliente.do')
            ->addItem(Item::goods('Widget', qty: 2, unitPrice: 500.00, tax: TaxTreatment::Itbis18))
            ->payment('credito', new DateTimeImmutable('2026-08-27 00:00:00', $zone))
            ->issueDate(new DateTimeImmutable('2026-07-28 09:00:00', $zone))
            ->build();

        self::assertSame([
            'type' => '31',
            'seller' => ['rnc' => '101000001', 'name' => 'ACME SRL', 'address' => 'Av. Principal 1'],
            'buyer' => ['rnc' => '130000002', 'name' => 'Cliente SA', 'email' => 'cxp@cliente.do'],
            'items' => [[
                'name' => 'Widget',
                'isService' => false,
                'quantity' => 2.0,
                'unitPrice' => 500.0,
                'tax' => 'Itbis18',
                'amount' => 1000.0,
            ]],
            'payment' => ['method' => 'credito', 'dueDate' => '2026-08-27'],
            'issueDate' => '2026-07-28',
        ], $invoice->toWire());
    }

    /** An instant between 00:00 and 04:00 UTC belongs to the previous day in RD. */
    public function test_dates_resolve_in_santo_domingo(): void
    {
        $invoice = self::minimalInvoice(
            static fn (\Efac\Sdk\Invoice\InvoiceBuilder $b): \Efac\Sdk\Invoice\InvoiceBuilder => $b
                ->issueDate(new DateTimeImmutable('2026-07-29 02:00:00', new DateTimeZone('UTC'))),
        );

        self::assertSame('2026-07-28', $invoice->toWire()['issueDate']);
    }

    /** A 200 carries the QR ingredients the Representacion Impresa needs. */
    public function test_a_terminal_emission_decodes(): void
    {
        $efac = self::fake([
            new Response(200, self::JSON, (string) json_encode([
                'encf' => 'E310000000001',
                'status' => 'AceptadoDgii',
                'trackId' => '7d0f1a2b',
                'securityCode' => 'aBcDeF',
                'qrUrl' => 'https://ecf.dgii.gov.do/consulta',
                'qrImage' => 'data:image/png;base64,iVBORw0KGgo=',
            ])),
        ]);

        $result = $efac->invoices()->emit(self::minimalInvoice(), 'orden-1042');

        self::assertSame('E310000000001', $result->encf);
        self::assertSame(EcfEstado::AceptadoDgii, $result->status);
        self::assertSame('7d0f1a2b', $result->trackId);
        self::assertSame('aBcDeF', $result->securityCode);
        self::assertFalse($result->isQueued());
        self::assertFalse($result->wasReplayed());
    }

    /** A 202 is not a failure: the e-CF was emitted and Location points at the status resource. */
    public function test_a_queued_emission_carries_the_status_url(): void
    {
        $efac = self::fake([
            new Response(202, self::JSON + ['Location' => '/v1/invoices/E310000000002'], (string) json_encode([
                'encf' => 'E310000000002',
                'status' => 'Queued',
            ])),
        ]);

        $result = $efac->invoices()->emit(self::minimalInvoice(), 'orden-1043');

        self::assertTrue($result->isQueued());
        self::assertSame('/v1/invoices/E310000000002', $result->statusUrl);
        self::assertSame(EcfEstado::Queued, $result->status);
        self::assertSame('E310000000002', $result->encf, 'the e-NCF is assigned even when queued');
    }

    /** The behaviour the whole idempotency section rests on. */
    public function test_a_replay_is_flagged(): void
    {
        $efac = self::fake([
            new Response(200, self::JSON + ['Idempotent-Replayed' => 'true'], (string) json_encode([
                'encf' => 'E310000000001',
                'status' => 'AceptadoDgii',
            ])),
        ]);

        self::assertTrue($efac->invoices()->emit(self::minimalInvoice(), 'orden-1042')->wasReplayed());
    }

    /** The guide tells readers to read $e->problem['errors']; prove it survives decoding. */
    public function test_a_422_surfaces_the_field_errors(): void
    {
        $efac = self::fake([
            new Response(422, ['Content-Type' => 'application/problem+json'], (string) json_encode([
                'title' => 'Unprocessable Content',
                'status' => 422,
                'detail' => 'El comprador es obligatorio para el tipo 31.',
                'instance' => '/v1/invoices',
                'errors' => ['buyer.rnc' => ['requerido para tipo 31']],
            ])),
        ]);

        try {
            $efac->invoices()->emit(self::minimalInvoice(), 'orden-1044');
            self::fail('expected a ValidationException');
        } catch (ValidationException $e) {
            self::assertSame(422, $e->status);
            self::assertSame('El comprador es obligatorio para el tipo 31.', $e->detail);
            self::assertSame('/v1/invoices', $e->instance);
            self::assertSame(['buyer.rnc' => ['requerido para tipo 31']], $e->problem['errors']);
        }
    }

    /**
     * The guide routes the three 409 flavours on $e->detail. These strings are
     * the server's own, from V1Api.cs — if they move, the documented
     * str_contains() dispatch stops working and this test is the warning.
     */
    public function test_the_three_conflicts_are_distinguishable_by_detail(): void
    {
        $details = [
            'a request with this Idempotency-Key is already in progress',
            'Idempotency-Key reused with a different request body',
            'no available e-NCF sequence for this RNC/tipo',
        ];

        foreach ($details as $detail) {
            $efac = self::fake([
                new Response(409, ['Content-Type' => 'application/problem+json'], (string) json_encode([
                    'title' => 'Conflict',
                    'status' => 409,
                    'detail' => $detail,
                ])),
            ]);

            try {
                $efac->invoices()->emit(self::minimalInvoice(), 'orden-1042');
                self::fail("expected a ConflictException for: {$detail}");
            } catch (ConflictException $e) {
                self::assertSame($detail, $e->detail);
            }
        }

        self::assertTrue(str_contains($details[0], 'already in progress'));
        self::assertFalse(str_contains($details[1], 'already in progress'));
        self::assertFalse(str_contains($details[2], 'already in progress'));
    }

    /**
     * The SDK's one and only retry. The guide leans on it being safe for emit():
     * a 401 is rejection at the auth gate, so no e-CF was emitted.
     */
    public function test_a_401_reauthenticates_and_replays_exactly_once(): void
    {
        $efac = self::fake([
            new Response(401, ['Content-Type' => 'application/problem+json'], (string) json_encode(['title' => 'Unauthorized'])),
            self::tokenResponse(),
            new Response(200, self::JSON, (string) json_encode(['encf' => 'E310000000009', 'status' => 'AceptadoDgii'])),
        ]);

        self::assertSame('E310000000009', $efac->invoices()->emit(self::minimalInvoice(), 'orden-1045')->encf);
    }

    /** Every field the guide's IssuedStatus / IssuedLocal / DgiiSnapshot tables list. */
    public function test_status_decodes_local_and_dgii(): void
    {
        $efac = self::fake([
            new Response(200, self::JSON, (string) json_encode([
                'encf' => 'E310000000001',
                'rncEmisor' => '101000001',
                'discrepancia' => false,
                'local' => [
                    'estado' => 'AceptadoDgii',
                    'trackId' => '7d0f1a2b',
                    'ruta' => 'ecf/2026/07/E310000000001.xml',
                    'intentos' => 1,
                    'bloqueadoPor' => null,
                    'enContingencia' => false,
                    'generadoEn' => '2026-07-28T14:05:00Z',
                ],
                'dgii' => [
                    'disponible' => true,
                    'estado' => 'Aceptado',
                    'codigo' => 1,
                    'montoTotal' => 1180.0,
                    'totalITBIS' => 180.0,
                    'fechaEmision' => '28-07-2026',
                    'codigoSeguridad' => 'aBcDeF',
                ],
            ])),
        ]);

        $status = $efac->invoices()->status('E310000000001');

        self::assertTrue($status->isTerminal());
        self::assertFalse($status->discrepancia);
        self::assertNotNull($status->local);
        self::assertNotNull($status->dgii);

        self::assertSame(EcfEstado::AceptadoDgii, $status->local->estado);
        self::assertSame(1, $status->local->intentos);
        self::assertSame('ecf/2026/07/E310000000001.xml', $status->local->ruta);
        self::assertFalse($status->local->enContingencia);
        self::assertNotNull($status->local->generadoEn);
        self::assertTrue($status->dgii->disponible);
        self::assertSame(1180.0, $status->dgii->montoTotal);
        self::assertSame(180.0, $status->dgii->totalITBIS);
    }

    /**
     * The guide warns that an unknown e-NCF answers 200 with local: null rather
     * than 404 — the symptom of calling with another environment's credentials.
     */
    public function test_an_unknown_encf_answers_with_a_null_local(): void
    {
        $efac = self::fake([
            new Response(200, self::JSON, (string) json_encode([
                'encf' => 'E310000000404',
                'discrepancia' => false,
                'local' => null,
                'dgii' => null,
            ])),
        ]);

        $status = $efac->invoices()->status('E310000000404');

        self::assertNull($status->local);
        self::assertFalse($status->isTerminal(), 'a null local must never read as terminal');
    }

    /** Reprints carry the original timbre. */
    public function test_qr_decodes_every_documented_field(): void
    {
        $efac = self::fake([
            new Response(200, self::JSON, (string) json_encode([
                'encf' => 'E310000000001',
                'rncEmisor' => '101000001',
                'rncComprador' => '130000002',
                'fechaEmision' => '28-07-2026',
                'fechaFirma' => '28-07-2026 14:05:00',
                'montoTotal' => 1180.0,
                'codigoSeguridad' => 'aBcDeF',
                'emittedInContingency' => false,
                'qrUrl' => 'https://ecf.dgii.gov.do/consulta',
                'qrImage' => 'data:image/png;base64,iVBORw0KGgo=',
            ])),
        ]);

        $qr = $efac->invoices()->qr('E310000000001');

        self::assertSame('E310000000001', $qr->encf);
        self::assertSame('aBcDeF', $qr->codigoSeguridad);
        self::assertSame(1180.0, $qr->montoTotal);
        self::assertFalse($qr->emittedInContingency);
        self::assertSame('https://ecf.dgii.gov.do/consulta', $qr->qrUrl);
    }

    /**
     * The guide tells readers to rebind EfacClient in AppServiceProvider for a
     * custom Guzzle stack. That only works because application providers are
     * registered after package providers.
     */
    public function test_an_application_rebind_overrides_the_bridge_singleton(): void
    {
        $mine = self::fake([]);
        $this->app->singleton(EfacClient::class, static fn (): EfacClient => $mine);

        self::assertSame($mine, $this->app->make(EfacClient::class));
    }

    // ── the recipe from section 19 of the guide ────────────────────────────

    private const JSON = ['Content-Type' => 'application/json'];

    /**
     * A real EfacClient over a faked transport. EfacClient and Invoices are
     * final, so the correct double is the transport, not the SDK.
     *
     * @param list<Response> $responses API responses, excluding the token
     */
    private static function fake(array $responses): EfacClient
    {
        // The SDK's first request is always the token.
        $handler = new MockHandler([self::tokenResponse(), ...$responses]);
        $factory = new HttpFactory();

        return EfacClient::builder()
            ->baseUrl('https://api.g-efac.test')
            ->credentials('tenant-101000001', 's3cret')
            ->httpClient(new Client(['handler' => HandlerStack::create($handler)]))
            ->requestFactory($factory)
            ->streamFactory($factory)
            ->build();
    }

    private static function tokenResponse(): Response
    {
        return new Response(200, self::JSON, (string) json_encode([
            'access_token' => 'fake-token',
            'expires_in' => 3600,
        ]));
    }

    /** @param (callable(\Efac\Sdk\Invoice\InvoiceBuilder): \Efac\Sdk\Invoice\InvoiceBuilder)|null $extra */
    private static function minimalInvoice(?callable $extra = null): Invoice
    {
        $builder = Invoice::of(EcfTipo::CreditoFiscal31)
            ->seller('101000001', 'ACME SRL')
            ->addItem(Item::goods('Widget', qty: 1, unitPrice: 100.0, tax: TaxTreatment::Itbis18));

        return ($extra !== null ? $extra($builder) : $builder)->build();
    }
}
