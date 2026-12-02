<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Customer;
use App\Models\CustomerAddress;
use Illuminate\Http\Request;

/**
 * The authenticated customer, and only their own records.
 *
 * Every customer endpoint works from this. No endpoint takes a customer id,
 * and every lookup of an owned record is scoped by customer_id in the query
 * rather than fetched and then checked - so a record belonging to someone else
 * is indistinguishable from one that does not exist.
 */
trait ResolvesCustomer
{
    protected function customer(Request $request): Customer
    {
        $customer = Customer::where('user_id', $request->user()?->id)->first();

        if ($customer === null) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        return $customer;
    }

    protected function ownAddress(Request $request, string $publicId): CustomerAddress
    {
        $address = CustomerAddress::where('public_id', $publicId)
            ->where('customer_id', $this->customer($request)->id)
            ->first();

        if ($address === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return $address;
    }
}
