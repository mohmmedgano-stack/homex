import { FaWhatsapp } from 'react-icons/fa';
import React, { useEffect, useState } from 'react';
import { StoreProvider, useStore } from './context/StoreContext';
import { Navbar } from './components/Navbar';
import { HeroBanner } from './components/HeroBanner';
import { FinderBanner, RegistryBanner } from './components/FinderBanner';
const ProductFinder = React.lazy(() => import('./components/ProductFinder').then((m) => ({ default: m.ProductFinder })));
import { DealersSection } from './components/DealersSection';
import { PaymentReturn } from './components/PaymentReturn';
import { searchProducts } from './lib/search';
import { productPath, productIdFromPath, policyKeyFromPath, orderFromPath, reviewFromPath, registryFromPath } from './lib/routes';
// pages a visitor may never open load on demand, so the home page starts faster
const PolicyPage = React.lazy(() => import('./components/PolicyPage').then((m) => ({ default: m.PolicyPage })));
const OrderPage = React.lazy(() => import('./components/OrderPage').then((m) => ({ default: m.OrderPage })));
const ReviewPage = React.lazy(() => import('./components/ReviewPage').then((m) => ({ default: m.ReviewPage })));
const ProductPage = React.lazy(() => import('./components/ProductPage').then((m) => ({ default: m.ProductPage })));
const CheckoutView = React.lazy(() => import('./components/CheckoutView').then((m) => ({ default: m.CheckoutView })));
const Lazy: React.FC<{ children: React.ReactNode }> = ({ children }) => (
  <React.Suspense fallback={<div className="flex-1 min-h-[60vh] flex items-center justify-center" aria-label="بيحمّل"><span className="w-8 h-8 rounded-full border-[3px] border-gold border-t-transparent animate-spin" /></div>}>{children}</React.Suspense>
);
// warm up the product page and checkout in the background once the home page is idle
if (typeof window !== 'undefined') {
  const warm = () => { import('./components/ProductPage'); import('./components/CheckoutView'); };
  'requestIdleCallback' in window ? (window as any).requestIdleCallback(warm, { timeout: 4000 }) : setTimeout(warm, 2500);
}
const RegistryPage = React.lazy(() => import('./components/RegistryPage').then((m) => ({ default: m.RegistryPage })));
const CompareModal = React.lazy(() => import('./components/CompareModal').then((m) => ({ default: m.CompareModal })));
import { POLICY_PAGES } from './lib/api';
import { ProductCard } from './components/ProductCard';
import { CartDrawer } from './components/CartDrawer';
import { WishlistDrawer } from './components/WishlistDrawer';
import { MobileBottomNav } from './components/MobileBottomNav';
import { PullToRefresh } from './components/PullToRefresh';
import { ToastContainer } from './components/Toast';
import { SplitWords, PageIn } from './components/fx/Effects';
import { initStoreMotion, revealIn } from './lib/fx';
import { ProductCategory } from './types';
import { 
  SlidersHorizontal, 
  Sparkles, 
  Phone, 
  MapPin, 
  Mail, 
  ShieldCheck, 
  Truck, 
  RotateCcw, 
  CreditCard,
  ChevronDown,
  Layers,
  ArrowUpDown,
  FilterX
} from 'lucide-react';

// Counts down to midnight — today's deals refresh daily
const DealCountdown: React.FC = () => {
  const calc = () => {
    const now = new Date();
    const end = new Date(now);
    end.setHours(24, 0, 0, 0);
    return Math.max(0, Math.floor((end.getTime() - now.getTime()) / 1000));
  };
  const [left, setLeft] = useState(calc);
  useEffect(() => {
    const t = setInterval(() => setLeft(calc()), 1000);
    return () => clearInterval(t);
  }, []);
  const pad = (n: number) => String(n).padStart(2, '0');
  const h = Math.floor(left / 3600), m = Math.floor((left % 3600) / 60), sec = left % 60;
  return (
    <span className="flex items-center gap-1.5 text-xs sm:text-sm font-bold">
      <span className="hidden min-[400px]:inline opacity-90">بتخلص بعد</span>
      <span dir="ltr" className="price flex gap-1">
        {[h, m, sec].map((v, i) => (
          <span key={i} className="bg-white text-sale rounded px-1.5 py-0.5 font-black">{pad(v)}</span>
        ))}
      </span>
    </span>
  );
};

const StoreContent: React.FC = () => {
  const { 
    currentView, 
    products, 
    categories, 
    selectedCategory, 
    setSelectedCategory,
    searchQuery,
    setSearchQuery,
    sortBy,
    setSortBy,
    setCurrentView,
    settings,
    selectedProduct,
    setSelectedProduct,
    catalogLoaded,
    showToast,
    refreshStore,
  } = useStore();

  // Influencer links: home-x.online/?coupon=CODE → remembered and applied at checkout
  useEffect(() => {
    const q = new URLSearchParams(location.search);
    const c = (q.get('coupon') || '').trim().toUpperCase().replace(/[^A-Z0-9_-]/g, '');
    if (!c) return;
    try { localStorage.setItem('homex_coupon', c); } catch { /* ignore */ }
    q.delete('coupon');
    history.replaceState(history.state, '', location.pathname + (q.toString() ? `?${q}` : '') + location.hash);
    setTimeout(() => showToast(`كود الخصم ${c} هيتطبق لوحده لما تكمّل طلبك`, 'success'), 900);
  }, []);

  /* ---- product pages: /product/ID-slug, kept in sync with the browser history ---- */
  const storeScroll = React.useRef(0);
  const pushedProduct = React.useRef(false);
  // open from a link (ad, WhatsApp share, Google)
  useEffect(() => {
    if (!catalogLoaded) return;
    const id = productIdFromPath();
    if (!id) return;
    const p = products.find((x) => String(x.id) === id);
    if (p) setSelectedProduct(p);
    else history.replaceState(null, '', '/');
  }, [catalogLoaded]);
  // «اختار جهازك المناسب»: from the home banner, the menu (event) or a #finder link
  const [finderOpen, setFinderOpen] = useState(() => typeof location !== 'undefined' && location.hash === '#finder');
  useEffect(() => {
    const open = () => setFinderOpen(true);
    window.addEventListener('homex:finder', open);
    return () => window.removeEventListener('homex:finder', open);
  }, []);
  // search link from Google's sitelinks search box (/?q=…)
  useEffect(() => {
    const q = new URLSearchParams(location.search).get('q');
    if (!q) return;
    setSearchQuery(q.slice(0, 80));
    history.replaceState(null, '', '/');
    setTimeout(() => document.getElementById('appliances-catalog-section')?.scrollIntoView({ behavior: 'smooth' }), 400);
  }, []);
  // category link from a product page's breadcrumb (/?c=<id>)
  useEffect(() => {
    if (!catalogLoaded) return;
    const c = new URLSearchParams(location.search).get('c');
    if (!c || !categories.some((x) => String(x.id) === c)) return;
    setSelectedCategory(c as any);
    history.replaceState(null, '', '/');
    setTimeout(() => document.getElementById('appliances-catalog-section')?.scrollIntoView({ behavior: 'smooth' }), 300);
  }, [catalogLoaded]);
  // clicking a product inside the store → new history entry
  // (layout effect: must remember the scroll position before the product page scrolls to the top)
  React.useLayoutEffect(() => {
    if (!selectedProduct) return;
    const path = productPath(selectedProduct as any);
    if (location.pathname !== path) {
      if (productIdFromPath()) history.replaceState({ homexProduct: true }, '', path);
      else {
        storeScroll.current = window.scrollY;
        history.pushState({ homexProduct: true }, '', path);
        pushedProduct.current = true;
      }
    }
    if (currentView !== 'store') setCurrentView('store');
  }, [selectedProduct?.id]);
  // back / forward buttons
  useEffect(() => {
    const onPop = () => {
      const id = productIdFromPath();
      if (id) {
        const p = products.find((x) => String(x.id) === id);
        if (p) { setSelectedProduct(p); return; }
      }
      if (selectedProduct) {
        setSelectedProduct(null);
        pushedProduct.current = false;
        const y = storeScroll.current;
        // wait for the store to lay out again before jumping back
        let tries = 0;
        const go = () => { window.scrollTo({ top: y }); if (Math.abs(window.scrollY - y) > 4 && tries++ < 20) setTimeout(go, 50); };
        requestAnimationFrame(() => requestAnimationFrame(go));
      }
    };
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, [products, selectedProduct?.id]);
  useEffect(() => {
    try { history.scrollRestoration = 'manual'; } catch { /* old browsers */ }
    const onClose = () => {
      if (!productIdFromPath()) return;
      history.pushState(null, '', '/');
      pushedProduct.current = false;
      setSelectedProduct(null);
    };
    window.addEventListener('homex:close-product', onClose);
    return () => window.removeEventListener('homex:close-product', onClose);
  }, []);
  const closeProduct = () => {
    if (pushedProduct.current) { history.back(); return; }
    history.pushState(null, '', '/');
    setSelectedProduct(null);
    window.scrollTo({ top: 0 });
  };
  // leaving the product page for checkout keeps the URL honest
  useEffect(() => {
    if (currentView === 'checkout' && selectedProduct) {
      setSelectedProduct(null);
      history.replaceState(null, '', '/');
      pushedProduct.current = false;
    }
  }, [currentView]);
  const STORE_INFO = settings;
  const [policyPage] = useState(policyKeyFromPath);
  const [orderPage] = useState(orderFromPath);
  const [reviewPage] = useState(reviewFromPath);
  // the bride's gift-list pages move between /w, /w/new and /w/CODE without reloading
  const [registry, setRegistry] = useState(registryFromPath);
  useEffect(() => {
    const on = () => setRegistry(registryFromPath());
    window.addEventListener('popstate', on);
    return () => window.removeEventListener('popstate', on);
  }, []);
  useEffect(() => {
    const target = { '#catalog': 'appliances-catalog-section', '#dealers': 'dealers-section' }[location.hash];
    if (!target) return;
    const t = setTimeout(() => document.getElementById(target)?.scrollIntoView({ behavior: 'smooth' }), 700);
    return () => clearTimeout(t);
  }, []);

  const [selectedBrand, setSelectedBrand] = useState<string>('all');
  // Picking a category (or brand) hides the home sections above the product list, so the page gets much shorter.
  // Without this the browser keeps the old scroll position, which now lands on the footer. Jump straight to the
  // list's top, before the screen is painted, instead.
  const firstCat = React.useRef(true);
  React.useLayoutEffect(() => {
    if (firstCat.current) { firstCat.current = false; return; }
    if (selectedProduct) return;
    const el = document.getElementById('appliances-catalog-section');
    if (!el) return;
    const top = el.getBoundingClientRect().top + window.scrollY - 96;
    window.scrollTo({ top: Math.max(0, selectedCategory === 'all' && selectedBrand === 'all' ? window.scrollY : top), behavior: 'instant' as ScrollBehavior });
  }, [selectedCategory, selectedBrand]);
  const [priceFilter, setPriceFilter] = useState<'all' | 'under2k' | '2k-6k' | '6k-15k' | 'above15k'>('all');

  // Extract unique brands
  const brands = Array.from(new Set(products.map(p => p.brand)));

  // Filter products — search first (ranked, understands spelling variants, synonyms and typos)
  const searched = searchQuery.trim() ? searchProducts(products, categories, searchQuery) : products;
  const rank = new Map(searched.map((p, i) => [p.id, i]));
  const filteredProducts = searched.filter(p => {
    // Category match
    const matchesCategory = selectedCategory === 'all' || p.category === selectedCategory;

    // Brand match
    const matchesBrand = selectedBrand === 'all' || p.brand === selectedBrand;

    // Price range match
    let matchesPrice = true;
    if (priceFilter === 'under2k') matchesPrice = p.price < 2000;
    else if (priceFilter === '2k-6k') matchesPrice = p.price >= 2000 && p.price <= 6000;
    else if (priceFilter === '6k-15k') matchesPrice = p.price > 6000 && p.price <= 15000;
    else if (priceFilter === 'above15k') matchesPrice = p.price > 15000;

    return matchesCategory && matchesBrand && matchesPrice;
  });

  // Sort products
  const sortedProducts = [...filteredProducts].sort((a, b) => {
    if (sortBy === 'price-asc') return a.price - b.price;
    if (sortBy === 'price-desc') return b.price - a.price;
    if (sortBy === 'rating') return b.rating - a.rating;
    if (sortBy === 'newest') return new Date(b.createdAt).getTime() - new Date(a.createdAt).getTime();
    // Default: best search match first, otherwise featured first
    if (searchQuery.trim()) return (rank.get(a.id) ?? 0) - (rank.get(b.id) ?? 0);
    return (b.isFeatured ? 1 : 0) - (a.isFeatured ? 1 : 0);
  });

  const activeCategoryInfo = categories.find(c => c.id === selectedCategory);

  const resetAllFilters = () => {
    setSelectedCategory('all');
    setSelectedBrand('all');
    setPriceFilter('all');
    setSearchQuery('');
    setSortBy('featured');
  };


  const priceTiers = [
    { id: 'all', label: 'كل الأسعار' },
    { id: 'under2k', label: 'أقل من 2,000' },
    { id: '2k-6k', label: '2,000 إلى 6,000' },
    { id: '6k-15k', label: '6,000 إلى 15,000' },
    { id: 'above15k', label: 'أكتر من 15,000' },
  ] as const;

  const discounted = [...products]
    .filter((p) => p.originalPrice && p.originalPrice > p.price && p.stock > 0)
    .sort((x, y) => (y.originalPrice! - y.price) / y.originalPrice! - (x.originalPrice! - x.price) / x.originalPrice!);
  const rails = [
    { title: 'عروض النهارده', head: 'bg-sale text-white', items: discounted.slice(0, 10), extra: <DealCountdown /> },
    { title: 'وصل حديثاً', head: 'bg-ink text-white', items: products.filter((p) => p.isNewArrival).slice(0, 10), extra: null },
    {
      title: 'أساسيات المطبخ',
      head: 'btn-gold',
      items: products.filter((p) => ['kettles', 'blenders', 'cooking'].includes(p.category)).slice(0, 10),
      extra: null,
    },
  ];

  // GSAP + Lenis: smooth scroll once, then reveal new cards/sections whenever the page content changes
  const pageRef = React.useRef<HTMLDivElement>(null);
  useEffect(() => { initStoreMotion(); }, []);
  const shownKey = sortedProducts.map((p) => p.id).join(',');
  useEffect(() => {
    const id = requestAnimationFrame(() => revealIn(pageRef.current));
    return () => cancelAnimationFrame(id);
  }, [shownKey, currentView, selectedProduct?.id, catalogLoaded]);

  const isFiltered = selectedCategory !== 'all' || selectedBrand !== 'all' || priceFilter !== 'all' || !!searchQuery;

  return (
    <div ref={pageRef} className="min-h-screen flex flex-col bg-page text-ink">
      <Navbar />

      {registry && currentView === 'store' ? (
        <PageIn key={(registry.code || '') + registry.k} className="flex-1 flex flex-col"><Lazy><RegistryPage code={registry.code} k={registry.k} /></Lazy></PageIn>
      ) : reviewPage && currentView === 'store' ? (
        <PageIn className="flex-1 flex flex-col"><Lazy><ReviewPage code={reviewPage.code} t={reviewPage.t} /></Lazy></PageIn>
      ) : selectedProduct && currentView === 'store' ? (
        <PageIn key={selectedProduct.id} className="flex-1 flex flex-col"><Lazy><ProductPage product={selectedProduct} onBack={closeProduct} /></Lazy></PageIn>
      ) : orderPage && currentView === 'store' ? (
        <PageIn className="flex-1 flex flex-col"><Lazy><OrderPage code={orderPage.code} t={orderPage.t} fresh={new URLSearchParams(location.search).get('pay') === 'success'} /></Lazy></PageIn>
      ) : policyPage && currentView === 'store' ? (
        <PageIn className="flex-1 flex flex-col"><Lazy><PolicyPage pageKey={policyPage} /></Lazy></PageIn>
      ) : currentView === 'checkout' ? (
        <main className="flex-1">
          <PageIn><Lazy><CheckoutView /></Lazy></PageIn>
        </main>
      ) : (
        <main className="flex-1 w-full max-w-7xl mx-auto px-3 sm:px-6 lg:px-8 py-4 sm:py-6 space-y-8 sm:space-y-12">
          <h1 className="sr-only">{settings.store_name || 'HOMEX'} هوم إكس | أجهزة منزلية بضمان حقيقي وشحن لكل محافظات مصر</h1>
          {!searchQuery && selectedCategory === 'all' && (
            <>
              <HeroBanner />

              {rails.map((rail) =>
                rail.items.length === 0 ? null : (
                  <section key={rail.title} data-reveal>
                    <div className={`flex items-center justify-between rounded-t-xl px-4 h-12 ${rail.head}`}>
                      <SplitWords as="h2" onScroll className="text-base sm:text-xl font-extrabold" text={rail.title} />
                      {rail.extra}
                    </div>
                    <div className="bg-white border border-t-0 border-line rounded-b-xl p-2.5 sm:p-4">
                      <div className="flex gap-2.5 sm:gap-4 overflow-x-auto no-scrollbar snap-x">
                        {rail.items.map((p) => (
                          <div key={p.id} className="snap-start shrink-0 w-[44%] min-[480px]:w-[31%] md:w-[23%] lg:w-[18.5%]">
                            <ProductCard product={p} compact />
                          </div>
                        ))}
                      </div>
                    </div>
                  </section>
                )
              )}

            </>
          )}

          {/* Full catalog */}
          <section id="appliances-catalog-section" className="scroll-mt-24">
            <div className="bg-white rounded-xl border border-line p-3 sm:p-4 mb-3 sm:mb-4 flex flex-wrap items-center justify-between gap-3">
              <div>
                <h2 className="text-lg sm:text-2xl font-extrabold text-ink">
                  {searchQuery ? `نتايج البحث: ${searchQuery}` : selectedCategory === 'all' ? 'كل المنتجات' : activeCategoryInfo?.name}
                </h2>
                <p className="text-xs sm:text-sm text-steel mt-0.5">{sortedProducts.length} منتج</p>
              </div>
              <div className="flex items-center gap-2 text-sm">
                {selectedBrand !== 'all' && (
                  <button onClick={() => setSelectedBrand('all')} className="h-10 px-3 rounded-lg bg-amber-50 border border-gold font-bold text-ink">
                    {selectedBrand.replace(/\s*\(.*?\)\s*/g, '')} ✕
                  </button>
                )}
                <select
                  value={priceFilter}
                  onChange={(e) => setPriceFilter(e.target.value as any)}
                  className="h-10 bg-white text-ink rounded-lg px-2 border border-line font-bold focus:outline-hidden focus:border-gold"
                  aria-label="السعر"
                >
                  <option value="all">كل الأسعار</option>
                  <option value="under2k">أقل من 2,000</option>
                  <option value="2k-6k">2,000 - 6,000</option>
                  <option value="6k-15k">6,000 - 15,000</option>
                  <option value="above15k">أكتر من 15,000</option>
                </select>
                <select
                  value={sortBy}
                  onChange={(e) => setSortBy(e.target.value as any)}
                  className="h-10 bg-white text-ink rounded-lg px-2 border border-line font-bold focus:outline-hidden focus:border-gold"
                  aria-label="ترتيب"
                >
                  <option value="featured">المميز</option>
                  <option value="price-asc">الأقل سعراً</option>
                  <option value="price-desc">الأعلى سعراً</option>
                  <option value="rating">الأعلى تقييماً</option>
                  <option value="newest">الأحدث</option>
                </select>
              </div>
            </div>

            {sortedProducts.length === 0 ? (
              <div className="bg-white rounded-xl border border-line py-16 text-center px-6">
                <h3 className="text-lg font-extrabold text-ink">مفيش منتجات مطابقة</h3>
                <p className="text-sm text-steel mt-2">جرّب كلمة بحث تانية أو امسح الفلاتر.</p>
                <button onClick={resetAllFilters} className="btn-gold mt-5 h-11 px-6 rounded-lg font-extrabold">
                  اعرض كل المنتجات
                </button>
              </div>
            ) : (
              <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-2.5 sm:gap-4">
                {sortedProducts.map((product) => (
                  <ProductCard key={product.id} product={product} />
                ))}
              </div>
            )}
          </section>
          {/* Extras come after the products: a customer who came to buy sees the devices first */}
          {!searchQuery && selectedCategory === 'all' && (
            <>
              <FinderBanner onOpen={() => setFinderOpen(true)} />

              <RegistryBanner />

              <DealersSection />

              {/* Brands */}
              {brands.length > 0 && (
              <section data-reveal className="bg-white rounded-xl border border-line p-4 sm:p-6">
                <SplitWords as="h2" onScroll className="block text-lg sm:text-xl font-extrabold text-ink mb-4" text="أشهر الماركات" />
                <div className="flex gap-2.5 sm:gap-3 overflow-x-auto no-scrollbar">
                  {brands.map((b) => (
                    <button
                      key={b}
                      onClick={() => {
                        setSelectedBrand(b);
                        requestAnimationFrame(() => document.getElementById('appliances-catalog-section')?.scrollIntoView({ behavior: 'smooth' }));
                      }}
                      className={`shrink-0 h-14 sm:h-16 px-5 sm:px-7 rounded-xl border-2 font-extrabold text-sm sm:text-base transition-colors ${
                        selectedBrand === b ? 'border-gold bg-amber-50 text-ink' : 'border-line text-ink hover:border-gold'
                      }`}
                    >
                      {b.replace(/\s*\(.*?\)\s*/g, '')}
                    </button>
                  ))}
                </div>
              </section>
              )}
            </>
          )}
        </main>
      )}

      <CartDrawer />
      <WishlistDrawer />
      <React.Suspense fallback={null}><CompareModal /></React.Suspense>
      {finderOpen && <React.Suspense fallback={null}><ProductFinder onClose={() => { setFinderOpen(false); if (location.hash === '#finder') history.replaceState(null, '', location.pathname + location.search); }} /></React.Suspense>}
      <ToastContainer />
      <PaymentReturn />
      <MobileBottomNav />
      {/* phones only; store pages and product pages (not checkout or the gift list, where a reload would lose typing) */}
      <PullToRefresh target={pageRef} enabled={currentView === 'store' && !registry && !reviewPage} onRefresh={() => { location.reload(); return new Promise(() => {}); }} />

      {/* pages with their own sticky action bar (product, checkout, gift list) don't need the floating button on top of it */}
      {STORE_INFO.whatsapp && currentView === 'store' && !selectedProduct && !registry && (
        <a
          href={`https://wa.me/${waNumber(STORE_INFO.whatsapp)}`}
          target="_blank"
          rel="noopener noreferrer"
          className={`fixed ${selectedProduct && currentView === 'store' ? 'bottom-36' : 'bottom-24'} md:bottom-6 left-4 z-40 w-14 h-14 rounded-full bg-[#25D366] text-white shadow-xl shadow-black/20 flex items-center justify-center hover:scale-105 transition-transform`}
          aria-label="كلمنا واتساب"
        >
          <FaWhatsapp className="w-8 h-8" />
        </a>
      )}

      <footer className="bg-ink text-white/75 text-sm mt-12 pb-[calc(env(safe-area-inset-bottom)+92px)] md:pb-0">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-10 sm:py-14">
          <div className="grid grid-cols-2 md:grid-cols-4 gap-8" data-reveal>
            <div className="col-span-2 md:col-span-1 space-y-4">
              <img src={settings.logo || '/logo.webp'} width={600} height={167} alt="HOMEX" className="h-10 w-auto" />
              <p className="leading-relaxed max-w-xs">كل أساسيات بيتك من أجهزة منزلية بضمان حقيقي، مع شحن لكل محافظات مصر.</p>
            </div>
            <div>
              <h4 className="text-gold-hi font-extrabold mb-4">الأقسام</h4>
              <ul className="space-y-2.5">
                {categories.map((c) => (
                  <li key={c.id}>
                    <button
                      onClick={() => {
                        setSelectedCategory(c.id);
                        requestAnimationFrame(() => document.getElementById('appliances-catalog-section')?.scrollIntoView({ behavior: 'smooth' }));
                      }}
                      className="hover:text-white"
                    >
                      {c.name}
                    </button>
                  </li>
                ))}
              </ul>
            </div>
            <div>
              <h4 className="text-gold-hi font-extrabold mb-4">{settings.footer_pages_title || 'خدمة العملاء'}</h4>
              <ul className="space-y-2.5">
                {(settings.pages ? settings.pages.filter((pg) => pg.inFooter).map((pg) => ({ key: pg.slug, title: pg.title })) : POLICY_PAGES).map((pg) => (
                  <li key={pg.key}>
                    <a href={`/p/${pg.key}`} className="hover:text-white">{pg.title}</a>
                  </li>
                ))}
              </ul>
            </div>
            <div>
              <h4 className="text-gold-hi font-extrabold mb-4">تواصل معانا</h4>
              <ul className="space-y-2.5">
                {STORE_INFO.phone && (
                  <li className="flex items-center gap-2">
                    <Phone className="w-4 h-4 shrink-0 text-gold-hi" />
                    <a href={`tel:${STORE_INFO.phone}`} dir="ltr" className="hover:text-white">{STORE_INFO.phone}</a>
                  </li>
                )}
                {STORE_INFO.email && (
                  <li className="flex items-center gap-2">
                    <Mail className="w-4 h-4 shrink-0 text-gold-hi" />
                    <a href={`mailto:${STORE_INFO.email}`} className="hover:text-white">{STORE_INFO.email}</a>
                  </li>
                )}
                {STORE_INFO.address && (
                  <li className="flex items-start gap-2">
                    <MapPin className="w-4 h-4 shrink-0 mt-0.5 text-gold-hi" />
                    <span>{STORE_INFO.address}</span>
                  </li>
                )}
                <li className="flex items-center gap-2">
                  <Truck className="w-4 h-4 shrink-0 text-gold-hi" /> توصيل لكل المحافظات
                </li>
                {(settings.facebook || settings.instagram || settings.tiktok) && (
                  <li className="flex gap-3 pt-2">
                    {settings.facebook && <a href={settings.facebook} target="_blank" rel="noopener noreferrer" className="hover:text-white underline underline-offset-4">فيسبوك</a>}
                    {settings.instagram && <a href={settings.instagram} target="_blank" rel="noopener noreferrer" className="hover:text-white underline underline-offset-4">إنستجرام</a>}
                    {settings.tiktok && <a href={settings.tiktok} target="_blank" rel="noopener noreferrer" className="hover:text-white underline underline-offset-4">تيك توك</a>}
                  </li>
                )}
              </ul>
            </div>
          </div>
          <div className="border-t border-white/10 mt-10 pt-5 flex flex-wrap items-center justify-between gap-3 text-xs text-white/50">
            <p dir="rtl">© {new Date().getFullYear()} <span dir="ltr">Gano Media</span>. كل الحقوق محفوظة.</p>
          </div>
        </div>
      </footer>
    </div>
  );
};

export default function App() {
  return (
    <StoreProvider>
      <StoreContent />
    </StoreProvider>
  );
}

/** Egyptian numbers → international format for wa.me (01xxxxxxxxx → 201xxxxxxxxx) */
function waNumber(n: string) {
  const d = n.replace(/\D/g, '');
  if (d.startsWith('00')) return d.slice(2);
  if (d.startsWith('0')) return '2' + d;
  return d;
}
