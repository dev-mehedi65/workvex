# WORKVEX — দৈনিক খরচ খাতা

প্রজেক্ট-ভিত্তিক দৈনিক খরচ, কর্মীর বিল, হাজিরা, অ্যাডভান্স, পেরোল ও স্টক হিসাবের ওয়েব অ্যাপ (PWA)।

## 🔴 Live Demo
**https://dev-mehedi65.github.io/workvex/**

> GitHub Pages-এ PHP চলে না, তাই ডেমোটি "ব্রাউজার-মোডে" চলে — সব তথ্য শুধু আপনার ব্রাউজারে (localStorage) থাকে।
> প্রথমবার খুললে একটা নতুন অ্যাকাউন্ট বানিয়ে ঢুকুন।

## আসল সার্ভারে বসানো (cPanel)
1. সব ফাইল `public_html`-এ আপলোড করুন।
2. পাশে একটা `config.php` বানান (`$DB_HOST`, `$DB_NAME`, `$DB_USER`, `$DB_PASS`) — এটা রিপোতে রাখবেন না।
3. `api.php` প্রথম চালুতেই নিজে টেবিল বানিয়ে নেবে।

## টেক
- Frontend: একক `index.html` (vanilla JS, PWA)
- Backend: `api.php` (PHP + MySQL / PDO)
- অ্যান্ড্রয়েড অটো-আপডেট: `app/update.php`
