import Alpine from 'alpinejs';
import purchaseForm from './purchase-form';

Alpine.data('purchaseForm', purchaseForm);

window.Alpine = Alpine;
Alpine.start();
