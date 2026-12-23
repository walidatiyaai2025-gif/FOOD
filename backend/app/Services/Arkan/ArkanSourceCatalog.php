<?php

namespace App\Services\Arkan;

use InvalidArgumentException;

final class ArkanSourceCatalog
{
    // Untrusted Connector responses and admin input cannot add source tables or columns.
    private const COLUMNS = [
        'gl_Currencys' => ['ID', 'Code', 'Name_Ar', 'Name_En', 'CurrencyRate', 'AccountID', 'Status', 'InsertDateTime', 'UpdateDateTime'],
        'gl_TempEntryHeader' => ['HeaderID', 'TransDate', 'BranchID', 'DocType', 'ReceiptNo', 'TransVal', 'CurrencyId', 'CurrencyRate', 'ReviewDone', 'Posted', 'Status', 'InsertDateTime', 'UpdateDateTime'],
        'gl_TempEntryDetails' => ['DetailID', 'HeaderID', 'DrCrFlag', 'EntryType', 'EntryID', 'AccountID', 'CurrencyId', 'CurrencyRate', 'AccountValue', 'Status', 'InsertDateTime', 'UpdateDateTime'],
        'wh_PrTransDtls' => ['DetailId', 'EntryHeaderId', 'PrHeaderId', 'TransHeaderId', 'TransVal'],

        'wh_PrTrans' => ['ID', 'ReceiptNo', 'TransDate', 'BranchID', 'glEntryHeaderId', 'PrTransType', 'TransVal', 'InvHeaderID', 'CustomerId', 'SupplierId', 'SalesRepId', 'PaymentType', 'PayType', 'StoreId', 'GlPosted', 'CloseStatus', 'CurrencyId', 'CurrencyRate', 'AccountID', 'CashBoxNo', 'BankId', 'Status', 'InsertDateTime', 'UpdateDateTime'],
        'wh_PrTransTypes' => ['PrTypeId', 'PrTypeName', 'PrTypeNameEn', 'Status'],
        'wh_TransTypes' => ['ID', 'Name', 'Caption_Ar', 'Caption_En', 'Description'],
        'wh_CustomerItemsPrice' => ['ID', 'CustomerID', 'ItemID', 'Package', 'ItemPrice', 'DiscountPercent', 'Discount', 'InsertDateTime', 'UpdateDateTime'],
        'gl_EntryHeader' => ['HeaderID', 'TransDate', 'BranchID', 'DocType', 'ReceiptNo', 'TransVal', 'CurrencyId', 'CurrencyRate', 'Posted', 'Status', 'InsertDateTime', 'UpdateDateTime'],
        'gl_EntryDetails' => ['DetailId', 'HeaderId', 'AccountID', 'CurrencyId', 'CurrencyRate', 'DrCrFlag', 'AccountValue', 'Status', 'InsertDateTime', 'UpdateDateTime'],
        'gl_AccountsBranch' => ['ID', 'ParentID', 'BranchId', 'Status'],

        'wh_Customers' => ['ID', 'Name_Ar', 'Name_En', 'Code', 'Mobile', 'Phone1', 'email',
            'Address', 'Address2', 'StreetName', 'CityID', 'RegionID', 'DistrictID', 'Latitude',
            'Longitude', 'PriceID', 'CreditLimit', 'SalesRepId', 'Status', 'Inactive', 'InsertDateTime', 'UpdateDateTime', 'CreditPeriod', 'GlAccId'],
        'wh_ItemGroups' => ['ID', 'Code', 'Name_AR', 'Name_Ar', 'Name_En', 'Status', 'InsertDateTime', 'UpdateDateTime'],
        'wh_ItemSubGroups' => ['ID', 'ParentID', 'Code', 'Name_AR', 'Name_Ar', 'Name_En', 'Status', 'InsertDateTime', 'UpdateDateTime'],
        'wh_Items' => ['ID', 'Name_Ar', 'Name_En', 'Code', 'Notes', 'Status', 'Inactive',
            'ItemGroupId', 'ItemSubGroupId', 'Pkg1Qty', 'Pkg2Qty', 'Pkg3Qty',
            'Pkg4Qty', 'Pkg5Qty', 'Pkg1Name', 'Pkg2Name', 'Pkg3Name',
            'Pkg4Name', 'Pkg5Name', 'Pkg1Price1', 'Pkg1Price2', 'Pkg1Price3',
            'Pkg1Price4', 'Pkg1Price5', 'Pkg2Price1', 'Pkg2Price2',
            'Pkg2Price3', 'Pkg2Price4', 'Pkg2Price5', 'Pkg3Price1', 'Pkg3Price2',
            'Pkg3Price3', 'Pkg3Price4', 'Pkg3Price5', 'Pkg4Price1', 'Pkg4Price2',
            'Pkg4Price3', 'Pkg4Price4', 'Pkg4Price5', 'Pkg5Price1', 'Pkg5Price2',
            'Pkg5Price3', 'Pkg5Price4', 'Pkg5Price5', 'InsertDateTime', 'UpdateDateTime'],
        'wh_SalesReps' => ['ID', 'Name_Ar', 'Name_En', 'Name', 'Code', 'Mobile',
            'Phone1', 'Status', 'Inactive'],
        'wh_PriceTypes' => ['ID', 'Name_Ar', 'Name_En', 'Code'],
        'wh_ItemBarCodes' => ['ID', 'ItemId', 'Package', 'ItemBarCode'],
        'wh_Stores' => ['ID', 'Name_Ar', 'Name_En', 'Code'],
        'wh_Cars' => ['ID', 'Name_Ar', 'Name_En', 'Code', 'CarNo', 'SalesRepId', 'StoreId', 'Status', 'Inactive'],
        'wh_TransHeader' => ['HeaderId', 'CustomerId', 'StoreId', 'SalesRepId', 'TransType', 'Code', 'TransDate', 'BranchID', 'SupplierId', 'PriceType', 'PayType', 'CarHeaderId', 'toStoreId', 'TransferHeaderID', 'ProductionId', 'SalesHeaderId', 'DocTransNo', 'ReferenceNo', 'HdrDiscount', 'HdrAddition', 'HdrTax', 'PaidCash', 'PaidByVisa', 'CurrencyRate', 'TotalCurrency', 'Periodterm', 'Notes', 'Total', 'NetTotal', 'Paid', 'Balance', 'CurrencyId', 'Status', 'InvStatus', 'GlPosted', 'CloseStatus', 'InsertDateTime', 'UpdateDateTime'],
        'wh_TransDetails' => ['DetailId', 'HeaderId', 'ItemID', 'ItemBarCode', 'Package', 'Qty', 'TransPkgQty1', 'TransPkgPrice1', 'Pkg2Qty', 'Pkg3Qty', 'Price', 'OriginalPrice', 'Value', 'DetailDiscount1', 'DetailDiscount2', 'DetailDiscount3', 'CostPrice', 'DetailRemark', 'ItemValue', 'ItemNetValue', 'DetailTax', 'Status', 'InsertDateTime', 'UpdateDateTime'],
    ];

    /** @return list<string> */
    public static function allowedColumns(string $table): array
    {
        if (! array_key_exists($table, self::COLUMNS)) {
            throw new InvalidArgumentException('Unknown Arkan source table.');
        }

        return self::COLUMNS[$table];
    }

    /** @return list<string> */
    public static function tables(): array
    {
        return array_keys(self::COLUMNS);
    }

    public static function primaryKey(string $table): string
    {
        self::allowedColumns($table);

        return match ($table) {
            'wh_TransHeader', 'wh_TransDetails', 'gl_EntryDetails', 'wh_PrTransDtls' => $table === 'wh_TransHeader' ? 'HeaderId' : 'DetailId',
            'gl_EntryHeader', 'gl_TempEntryHeader' => 'HeaderID',
            'gl_TempEntryDetails' => 'DetailID',
            'wh_PrTransTypes' => 'PrTypeId',
            default => 'ID',
        };
    }
}
