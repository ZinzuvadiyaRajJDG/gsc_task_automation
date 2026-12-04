<?php

namespace App\Services\Gsc;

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
     * @throws \App\Exceptions\GscException
     */
    public function listSites(GscConnection $connection): array;

    /**
     * Run ONE Search Analytics request.
     *
     * @param  array{startDate:string,endDate:string,dimensions:array<int,string>,type:string,rowLimit:int,startRow:int,dataState:string}  $body
     * @return array{rows:array<int,array{keys:array<int,string>,clicks:int,impressions:int,ctr:float,position:float}>,aggregation:?string,first_incomplete_date:?string}
     *
     * @throws \App\Exceptions\GscException
     */
    public function query(GscConnection $connection, string $property, array $body): array;
}
