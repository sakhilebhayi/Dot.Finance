<?php

use App\Providers\AppServiceProvider;
use App\Providers\BankServiceProvider;
use App\Providers\ControlsServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\HealthCheckServiceProvider;
use App\Providers\IntegrationServiceProvider;
use App\Providers\IntelligenceServiceProvider;
use App\Providers\JetstreamServiceProvider;
use App\Providers\PurchasesServiceProvider;
use App\Providers\ReportingServiceProvider;
use App\Providers\SalesServiceProvider;
use App\Providers\SharedDataServiceProvider;
use App\Providers\TaxServiceProvider;
use Dot\Connect\DotConnectServiceProvider;
use Dot\SsoClient\DotSsoServiceProvider;

return [
    AppServiceProvider::class,
    HealthCheckServiceProvider::class,
    FortifyServiceProvider::class,
    JetstreamServiceProvider::class,
    ControlsServiceProvider::class,
    SharedDataServiceProvider::class,
    IntelligenceServiceProvider::class,
    BankServiceProvider::class,
    PurchasesServiceProvider::class,
    ReportingServiceProvider::class,
    SalesServiceProvider::class,
    TaxServiceProvider::class,
    IntegrationServiceProvider::class,
    DotSsoServiceProvider::class,
    DotConnectServiceProvider::class,
];
