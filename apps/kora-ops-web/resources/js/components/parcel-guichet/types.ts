import type { SaleMobileMoneyAccount } from '@/components/sale/sale-types';

export type HubItem = {
    uuid: string;
    code: string;
    name: string;
    city: string;
    country: string;
    pricing_zone?: 'national' | 'A' | 'B' | 'C' | null;
    supports_weighing?: boolean;
    address?: string | null;
    agency_uuid?: string | null;
};

export type GoodsCategoryItem = {
    code: string;
    label: string;
};

export type CashSessionInfo = {
    is_open: boolean;
    is_partner: boolean;
    can_open: boolean;
    cash_opening_balance: number | null;
    cash_registers: { uuid: string; code: string; label: string }[];
    opening_accounts: SaleMobileMoneyAccount[];
    cash_register?: string | null;
    payment_accounts: Array<{
        uuid: string;
        network?: string | null;
        label?: string | null;
        opening_balance: number;
    }>;
};

export type ApiDepartureLeg = {
    departure_uuid: string;
    line_code: string | null;
    line_name: string | null;
    departure_at: string;
    arrival_at: string;
    origin_name: string;
    origin_city: string;
    destination_name: string;
    destination_city: string;
    capacity_grams: number | null;
    available_grams: number | null;
    capacity_status: 'available' | 'unknown' | 'insufficient';
};

export type ApiItinerary = {
    uuid: string;
    departure_at: string;
    arrival_at: string;
    connections_count: number;
    capacity_status: 'available' | 'unknown' | 'insufficient';
    assignable: boolean;
    transfer_wait_minutes: number[];
    legs: ApiDepartureLeg[];
};

export type PaymentMethod = 'cash' | 'mobile_money' | 'b2b' | 'wallet';

export type QuoteComponents = {
    transport: number;
    value_surcharge: number;
    customs_provision: number;
};

export type OutOfGaugeCatalogueItem = {
    code: string;
    label: string;
    family: string;
    handling_label: string | null;
    requires_registration_number: boolean;
    requires_fuel_drained: boolean;
    prices: Record<'national' | 'A' | 'B' | 'C', number | null>;
};

export type OutOfGaugeSelection = {
    code: string;
    quantity: number;
    registration_number?: string | null;
    fuel_drained?: boolean | null;
};

export type PricedOutOfGaugeItem = OutOfGaugeSelection & {
    label?: string | null;
    handling_label?: string | null;
    unit_price_fcfa?: number | null;
    total_fcfa?: number | null;
};

export type LiveQuote = {
    weight_grams: number;
    currency: string;
    components: QuoteComponents;
    approval_required: boolean;
    rates: {
        value_reference_basis_points: number;
        value_applied_basis_points: number;
    } | null;
    total: number;
    net: number | null;
    tax: number | null;
    tax_rate: string;
    estimated: boolean;
    out_of_gauge_items?: PricedOutOfGaugeItem[];
};

export type PreregisteredItem = {
    uuid: string;
    reference: string | null;
    sender_name: string;
    declared_grams: number;
    weight_grams: number | null;
};

export type CounterPreregistration = {
    uuid: string;
    reference: string | null;
    destination_hub_uuid: string;
    sender_name: string;
    sender_phone: string;
    recipient_name: string;
    recipient_phone: string;
    contents: string;
    weight_grams: number;
    declared_value: number | null;
    goods_category: string | null;
    is_out_of_gauge: boolean;
    out_of_gauge_items: OutOfGaugeSelection[];
};

export type DirectSalePayload = {
    idempotency_key: string;
    deposit_hub_uuid: string;
    destination_hub_uuid: string;
    pickup_point_hub_uuid?: string | null;
    weight_grams: number;
    sender_name: string;
    depositor_name?: string | null;
    sender_phone: string;
    sender_notify: boolean;
    recipient_name: string;
    recipient_phone: string;
    recipient_notify: boolean;
    contents: string;
    declared_value: number;
    goods_category?: string | null;
    dimensions: string;
    is_out_of_gauge: boolean;
    out_of_gauge_items?: OutOfGaugeSelection[] | null;
    security_declaration: boolean;
    surcharge_basis_points?: number | null;
    tariff_reason?: string | null;
    approve_tariff?: boolean;
    itinerary_departure_uuids?: string[] | null;
    free_deposit: boolean;
    payment_method: 'cash' | 'mobile_money';
    cash_received_amount?: number | null;
    agency_payment_account_uuid?: string | null;
    provider_reference?: string | null;
    mobile_money_network?: string | null;
    preregistered_parcel_uuid?: string | null;
};

export type DirectSaleResponse = {
    assignment_warning: string | null;
    parcel: {
        uuid: string;
        reference: string;
        status: string;
        sender_name: string;
        sender_phone: string;
        recipient_name: string;
        recipient_phone: string;
        weight_grams: number;
        declared_value: number | null;
        is_out_of_gauge?: boolean;
        out_of_gauge_items?: PricedOutOfGaugeItem[];
        origin_city: string;
        destination_city: string;
        deposit_hub_name: string;
        destination_hub_name: string;
    };
    quote: {
        total: number;
        net: number;
        tax: number;
        currency: string;
        components: QuoteComponents;
        out_of_gauge_items?: PricedOutOfGaugeItem[];
    };
    payment: {
        uuid: string;
        method: string;
        amount: number;
        cash_received_amount: number;
        change_amount: number;
    };
    documents: {
        label_url: string;
        label_pdf_url: string;
        thermal_receipt_url: string;
        tracking_url: string;
        receipt_url: string;
    };
};
