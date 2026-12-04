import { initLiveFilters } from './live-filters';
import '../css/signing-queue.css';

initLiveFilters(document.querySelector('[data-signing-queue]'), 'X-Signing-Fragment');
