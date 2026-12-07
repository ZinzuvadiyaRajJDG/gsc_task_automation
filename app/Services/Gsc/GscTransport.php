<?php

namespace App\Services\Gsc;

use App\Exceptions\GscException;
use App\Models\GscConnection;

/**
 * Thin boundary around the Search Console API so the collection logic can be tested with
 * explicit test doubles - a double is never evidence of live access.
 */
interface GscTransport
{
    /**
     * @return array<int,array{siteUrl:string,permissionLevel:string}>
     *
     * @throws GscException
     */
    public function listSites(GscConnection $connection): array;

    /**
     * Run ONE Search Analytics request.
     *
     * @param  array{startDate:string,endDate:string,dimensions:array<int,string>,type:string,rowLimit:int,startRow:int,dataState:string}  $body
     * @return array{rows:array<int,array{keys:array<int,string>,clicks:int,impressions:int,ctr:float,position:float}>,aggregation:?string,first_incomplete_date:?string}
     *
     * @throws GscException
     */
    public function query(GscConnection $connection, string $property, array $body): array;

    /**
     * Ask Google's URL Inspection API what it currently knows about ONE URL of the property
     * (index status and structured-data results). Google's last known state, not a live crawl.
     *
     * @return array{verdict:?string,coverage_state:?string,indexing_state:?string,robots_txt_state:?string,page_fetch_state:?string,last_crawl_time:?string,google_canonical:?string,user_canonical:?string,rich_verdict:?string,rich_items:array<int,array{type:?string,issues:array<int,array{severity:?string,message:?string}>}>}
     *
     * @throws GscException
     */
    public function inspectUrl(GscConnection $connection, string $property, string $url): array;
}
