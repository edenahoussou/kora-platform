// Screens where staff face a customer or handle money: no music, no popup.
const QUIET_PAGES =
    /sale|cash|boarding|parcel|refund|assisted-booking|remittance|settlement/;

export function isQuietPage(url: string): boolean {
    return QUIET_PAGES.test(url.split('?')[0]);
}
