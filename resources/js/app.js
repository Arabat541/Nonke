import Alpine from 'alpinejs';
import purchaseForm from './purchase-form';
import transferForm from './transfer-form';
import inventoryCount from './inventory-count';

Alpine.data('purchaseForm', purchaseForm);
Alpine.data('transferForm', transferForm);
Alpine.data('inventoryCount', inventoryCount);

window.Alpine = Alpine;
Alpine.start();
