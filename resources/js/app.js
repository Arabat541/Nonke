import Alpine from 'alpinejs';
import purchaseForm from './purchase-form';
import transferForm from './transfer-form';

Alpine.data('purchaseForm', purchaseForm);
Alpine.data('transferForm', transferForm);

window.Alpine = Alpine;
Alpine.start();
