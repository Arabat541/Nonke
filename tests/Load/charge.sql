-- Test de charge : douze boutiques et deux ans d'activité, ajoutés aux données d'essai (DatabaseSeeder puis DemoSeeder).
-- Écrit directement dans les tables, en dehors des actions : JAMAIS dans une base réelle. Mesure : tests/Load/mesure.php.
SET cte_max_recursion_depth = 1000000;

INSERT INTO shops (name,city,receipt_prefix,is_active,created_at,updated_at)
 WITH RECURSIVE n AS (SELECT 1 i UNION ALL SELECT i+1 FROM n WHERE i<10) SELECT 'Nonké',CONCAT('Ville ',i),CONCAT('V',i,'X'),1,NOW(),NOW() FROM n;
CREATE TEMPORARY TABLE sh AS SELECT id, ROW_NUMBER() OVER (ORDER BY id)-1 r FROM shops;
SET @shops = (SELECT COUNT(*) FROM shops);
SET @models = (SELECT COUNT(*) FROM phone_models);

INSERT INTO customers (id,name,phone,origin_shop_id,created_at,updated_at)
 WITH RECURSIVE n AS (SELECT 1 i UNION ALL SELECT i+1 FROM n WHERE i<12000) SELECT 100000+i,CONCAT('Client ',i),CONCAT('07',LPAD(i,8,'0')),sh.id,NOW(),NOW() FROM n JOIN sh ON sh.r=i%@shops;

-- Un arrivage de vingt téléphones environ par facture ; une sur trois encore à payer en partie.
CREATE TEMPORARY TABLE p (i INT PRIMARY KEY, s BIGINT, f BIGINT, d DATETIME, total INT, paid INT);
INSERT INTO p WITH RECURSIVE n AS (SELECT 1 i UNION ALL SELECT i+1 FROM n WHERE i<3300)
 SELECT i, sh.id, 1+i%3, DATE_SUB(NOW(), INTERVAL FLOOR(i*750/3300)+1 DAY), 2000000, IF(i%3=0 AND i<600,1200000,2000000) FROM n JOIN sh ON sh.r=i%@shops;
INSERT INTO purchases (id,shop_id,user_id,supplier,supplier_id,invoice_number,purchased_on,due_on,warranty_days,total,idempotency_key,created_at,updated_at)
 SELECT 100000+i,s,1,'Fournisseur',f,CONCAT('F',i),d,DATE_ADD(d,INTERVAL 30 DAY),90,total,UUID(),d,d FROM p;
INSERT INTO supplier_ledger_entries (shop_id,supplier_id,purchase_id,type,amount,document_type,document_id,user_id,created_at) SELECT s,f,100000+i,'achat',total,'purchase',100000+i,1,d FROM p;
INSERT INTO supplier_payments (id,shop_id,supplier_id,kind,source,reference,amount,paid_on,user_id,created_at) SELECT 100000+i,s,f,'paiement','banque',CONCAT('VIR',i),paid,d,1,d FROM p;
INSERT INTO supplier_ledger_entries (shop_id,supplier_id,purchase_id,type,amount,document_type,document_id,user_id,created_at) SELECT s,f,100000+i,'paiement',-paid,'supplier_payment',100000+i,1,d FROM p;

-- Téléphones : 60 000 vendus, 4 000 encore en stock.
CREATE TEMPORARY TABLE nn (i INT PRIMARY KEY, s BIGINT, sold DATETIME, bought DATETIME, cost INT, price INT, m BIGINT, c BIGINT);
INSERT INTO nn WITH RECURSIVE n AS (SELECT 1 i UNION ALL SELECT i+1 FROM n WHERE i<64000)
 SELECT i, sh.id, DATE_SUB(NOW(), INTERVAL FLOOR(i*730/60000)*1440+(i%600) MINUTE), DATE_SUB(NOW(), INTERVAL (FLOOR(i*730/60000)+20)*1440 MINUTE), 60000+(i%9)*10000, 85000+(i%9)*12000, 1+i%@models, 100000+1+i%12000
 FROM n JOIN sh ON sh.r=i%@shops;
INSERT INTO devices (id,shop_id,phone_model_id,purchase_id,imei,`condition`,status,origin,acquisition_cost,repair_cost,sale_price,created_at,updated_at)
 SELECT 1000000+i,s,m,100000+1+i%3300,CONCAT('9',LPAD(i,14,'0')),IF(i%2,'neuf','occasion'),IF(i>60000,'en_stock','vendu'),'achat',cost,0,price,bought,bought FROM nn;
INSERT INTO sales (id,shop_id,customer_id,seller_id,status,number,subtotal,discount,total,warranty_days,paid_at,idempotency_key,created_at,updated_at)
 SELECT 1000000+i,s,c,2,'payee',CONCAT('Z',i),price,0,price,90,sold,CONCAT('z',i),sold,sold FROM nn WHERE i<=60000;
INSERT INTO sale_items (sale_id,item_type,item_id,quantity,unit_price,line_total,unit_cost,`condition`,purchase_id,label,created_at,updated_at)
 SELECT 1000000+i,'device',1000000+i,1,price,price,cost,IF(i%2,'neuf','occasion'),100000+1+i%3300,'Téléphone',sold,sold FROM nn WHERE i<=60000;
INSERT INTO stock_movements (shop_id,item_type,item_id,type,quantity,unit_cost,document_type,document_id,user_id,created_at) SELECT s,'device',1000000+i,'achat',1,cost,'purchase',100000+1+i%3300,1,bought FROM nn;
INSERT INTO stock_movements (shop_id,item_type,item_id,type,quantity,unit_cost,document_type,document_id,user_id,created_at) SELECT s,'device',1000000+i,'vente',-1,cost,'sale',1000000+i,2,sold FROM nn WHERE i<=60000;

-- Une vente sur dix est un crédit : acompte de 40 %, trois mensualités. Les plus anciens sont soldés, un récent sur sept est en retard.
CREATE TEMPORARY TABLE cr AS SELECT i,s,c,sold,price,ROUND(price*.4) dep,CEIL((price-ROUND(price*.4))/3) ins FROM nn WHERE i<=60000 AND i%10=0;
INSERT INTO customer_identities (id,shop_id,customer_id,type,number,issued_on,expires_on,photo_path,user_id,created_at,updated_at)
 SELECT 1000000+i,s,c,'cni',CONCAT('CI',i),'2022-01-01','2032-01-01','x.jpg',2,sold,sold FROM cr;
INSERT INTO credit_plans (id,shop_id,sale_id,customer_id,customer_identity_id,device_id,number,state,deposit,rhythm,installment_amount,reference_name,reference_phone,reference_link,issued_on,contract,
  penalty_type,penalty_value,penalty_rhythm,penalty_grace_days,default_days,notice_days,signed_at,signed_by,withdrawal_ends_on,settled_at,created_at,updated_at)
 SELECT 1000000+i,s,1000000+i,c,1000000+i,1000000+i,CONCAT('ZC',i),IF(sold<DATE_SUB(NOW(),INTERVAL 92 DAY) AND i%700<>0,'solde','en_cours'),dep,'mensuel',ins,'Référence','0500000000','Frère',sold,(SELECT contract FROM (SELECT contract FROM credit_plans WHERE contract IS NOT NULL LIMIT 1) t),
  'pourcentage',1,'mois',2,15,7,sold,2,DATE_ADD(sold,INTERVAL 3 DAY),IF(sold<DATE_SUB(NOW(),INTERVAL 92 DAY) AND i%700<>0,DATE_ADD(sold,INTERVAL 91 DAY),NULL),sold,sold FROM cr;
INSERT INTO installments (id,shop_id,credit_plan_id,position,due_on,amount,paid_amount,created_at,updated_at)
 SELECT (1000000+i)*4+k,s,1000000+i,k,DATE_ADD(sold,INTERVAL k MONTH),IF(k=3,price-dep-2*ins,ins),
  IF((sold<DATE_SUB(NOW(),INTERVAL 92 DAY) AND i%700<>0) OR (DATE_ADD(sold,INTERVAL k MONTH)<NOW() AND i%70<>0),IF(k=3,price-dep-2*ins,ins),0),sold,sold FROM cr JOIN (SELECT 1 k UNION SELECT 2 UNION SELECT 3) k;
INSERT INTO credit_payments (id,shop_id,credit_plan_id,number,amount,principal,penalty,balance_after,user_id,created_at)
 SELECT id,shop_id,credit_plan_id,CONCAT('ZE',id),amount,amount,0,0,2,TIMESTAMP(due_on,'09:00:00') FROM installments WHERE id>4000000 AND paid_amount>0;
INSERT INTO credit_allocations (credit_payment_id,installment_id,paid_on,principal,penalty) SELECT id,id,due_on,amount,0 FROM installments WHERE id>4000000 AND paid_amount>0;

INSERT INTO payments (shop_id,sale_id,kind,method,amount,user_id,created_at) SELECT s,1000000+i,'encaissement','especes',IF(i%10=0,ROUND(price*.4),price),2,sold FROM nn WHERE i<=60000;
INSERT INTO payments (shop_id,sale_id,credit_payment_id,kind,method,amount,user_id,created_at) SELECT q.shop_id,c.sale_id,q.id,'encaissement','especes',q.amount,2,q.created_at FROM credit_payments q JOIN credit_plans c ON c.id=q.credit_plan_id WHERE q.id>4000000;
INSERT INTO cash_movements (shop_id,place,method,amount,type,source_type,source_id,user_id,created_at)
 SELECT shop_id,'tiroir','especes',amount,IF(credit_payment_id IS NULL,'vente','echeance'),'payment',id,2,created_at FROM payments WHERE sale_id>1000000;

INSERT INTO activity_log (log_name,shop_id,description,subject_type,subject_id,causer_type,causer_id,properties,created_at,updated_at)
 WITH RECURSIVE n AS (SELECT 1 i UNION ALL SELECT i+1 FROM n WHERE i<200000) SELECT 'connexion',sh.id,'Connexion réussie',NULL,NULL,'App\\Models\\User',2,'[]',DATE_SUB(NOW(),INTERVAL i*5 MINUTE),NOW() FROM n JOIN sh ON sh.r=i%@shops;
ANALYZE TABLE shops,customers,purchases,supplier_ledger_entries,supplier_payments,devices,sales,sale_items,stock_movements,credit_plans,installments,credit_payments,credit_allocations,payments,cash_movements,activity_log;
