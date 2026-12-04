import { initLiveFilters } from './live-filters';
import '../css/verification-list.css';

initLiveFilters(document.querySelector('[data-verification-queue]'), 'X-Verification-Fragment', {
    fragment: 'queue',
    pageParam: 'page',
});
initLiveFilters(document.querySelector('[data-verification-history]'), 'X-Verification-Fragment', {
    fragment: 'history',
    pageParam: 'riwayat_page',
});
