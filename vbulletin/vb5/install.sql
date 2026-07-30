-- Paygate payment method — vBulletin 5.x (Connect)
-- Registers the method in the `paymentapi` table (same mechanism the stock
-- methods and third-party products like Stripe Checkout use).
--
-- NOTE: if your installation uses a table prefix, prepend it to `paymentapi`
-- (e.g. vb_paymentapi).
--
-- `settings` is a PHP-serialized array in the exact format the AdminCP
-- Payment API Manager expects (field => {type,value,validate}); the three
-- fields become editable inputs in AdminCP -> Paid Subscriptions ->
-- Payment API Manager -> Paygate.

INSERT INTO paymentapi
	(title, currency, recurring, classname, active, settings)
VALUES
	(
		'Paygate (Crypto)',
		'usd,eur,gbp,aud,cad',
		0,
		'paygate',
		1,
		'a:3:{s:7:"api_key";a:3:{s:4:"type";s:4:"text";s:5:"value";s:0:"";s:8:"validate";s:6:"string";}s:10:"api_secret";a:3:{s:4:"type";s:4:"text";s:5:"value";s:0:"";s:8:"validate";s:6:"string";}s:8:"base_url";a:3:{s:4:"type";s:4:"text";s:5:"value";s:20:"https://paygate.love";s:8:"validate";s:6:"string";}}'
	);

-- To remove:
-- DELETE FROM paymentapi WHERE classname = 'paygate';
