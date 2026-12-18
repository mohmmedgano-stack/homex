import React, { useState } from 'react';
import { OrderPage } from './OrderPage';
import { api, cartToken } from '../lib/api';
import { useStore } from '../context/StoreContext';
import { CustomerDetails, Order } from '../types';
import { EGYPT_GOVERNORATES, isEgyptMobile, isFullName, normalizePhone } from '../data/governorates';
import { getGift, clearGift } from '../lib/gift';
import { Gift as GiftIcon, ChevronDown, X, RotateCcw } from 'lucide-react';
import confetti from 'canvas-confetti';
import { 
  ArrowRight, 
  ShoppingBag, 
  CheckCircle2, 
  Truck, 
  CreditCard, 
  Banknote, 
  ShieldCheck, 
  Printer, 
  Share2, 
  ArrowLeft,
  Home
} from 'lucide-react';



export const CheckoutView: React.FC = () => {
  const { 
    cart, 
    cartTotal, 
    submitOrder,
    settings,
    setCurrentView, 
    showToast 
  } = useStore();

  // buying a gift from a bride's list: deliver to her saved address (default) or to the buyer
  const [gift, setGiftState] = useState(getGift);
  const [toBride, setToBride] = useState(true);
  const giftToBride = !!gift && toBride;
  // The customer's details from their last order on this phone, so ordering again takes two taps
  const SAVED_KEY = 'homex_customer';
  const blank: CustomerDetails = { name: '', phone: '', altPhone: '', email: '', city: '', address: '', notes: '', paymentMethod: 'cod' };
  const [saved, setSaved] = useState<Partial<CustomerDetails> | null>(() => {
    try { const v = JSON.parse(localStorage.getItem(SAVED_KEY) || 'null'); return v && v.phone ? v : null; } catch { return null; }
  });
  const [form, setForm] = useState<CustomerDetails>(() => ({ ...blank, ...(saved || {}), notes: '', paymentMethod: 'cod' }));
  const forgetMe = () => {
    try { localStorage.removeItem(SAVED_KEY); } catch { /* ignore */ }
    setSaved(null); setForm({ ...blank });
  };
  // extra fields (second phone, email, notes, coupon) stay folded so the form looks short
  const [moreOpen, setMoreOpen] = useState(() => { try { return !!(saved?.altPhone || saved?.email || localStorage.getItem('homex_coupon')); } catch { return false; } });

  const [isSubmitting, setIsSubmitting] = useState(false);
  // On the checkout page the floating bottom nav would sit on top of the order button: hide it here
  React.useEffect(() => {
    document.body.classList.add('co-page');
    return () => document.body.classList.remove('co-page');
  }, []);
  React.useEffect(() => {
    // cash on delivery is the default (what most customers trust); fall back only if the store turned it off
    if (settings.pay_cod === '0' && form.paymentMethod === 'cod') setForm((f) => ({ ...f, paymentMethod: settings.pay_card === '1' ? 'card' : settings.pay_vodafone ? 'vodafone' as any : 'instapay' as any }));
  }, [settings.pay_cod, settings.pay_card]);
  const [completedOrder, setCompletedOrder] = useState<Order | null>(null);

  const freeOver = Number(settings.free_shipping_over) || 0;
  const shippingFee = freeOver > 0 && cartTotal >= freeOver ? 0 : Number(settings.shipping_fee) || 0;
  const payOptions = [
    settings.pay_cod !== '0' && { id: 'cod' as const, title: 'الدفع عند الاستلام', sub: 'كاش للمندوب وقت ما تستلم' },
    settings.pay_card === '1' && { id: 'card' as const, title: 'فيزا / ماستركارد', sub: 'دفع آمن أونلاين، هتتحول لصفحة الدفع' },
    settings.pay_vodafone && { id: 'vodafone' as const, title: 'فودافون كاش', sub: `حوّل على ${settings.pay_vodafone}` },
    settings.pay_instapay && { id: 'instapay' as const, title: 'إنستاباي', sub: `حوّل على ${settings.pay_instapay}` },
  ].filter(Boolean) as { id: 'cod' | 'vodafone' | 'instapay'; title: string; sub: string }[];
  // Coupon (typed here, or saved from an influencer link ?coupon=CODE)
  const [couponInput, setCouponInput] = useState(() => { try { return localStorage.getItem('homex_coupon') || ''; } catch { return ''; } });
  const [coupon, setCoupon] = useState<{ code: string; discount: number; freeShipping: boolean; label: string } | null>(null);
  const [couponErr, setCouponErr] = useState('');
  const [couponBusy, setCouponBusy] = useState(false);
  const applyCoupon = async (code = couponInput, quiet = false) => {
    const c = code.trim();
    if (!c) return;
    setCouponBusy(true);
    try {
      const r = await api.post('coupon-check', { code: c, phone: form.phone, items: cart.map((i) => ({ productId: Number(i.product.id), quantity: i.quantity })) });
      setCoupon(r); setCouponErr('');
      try { localStorage.setItem('homex_coupon', r.code); } catch { /* ignore */ }
      if (!quiet) showToast(`اتطبق ${r.label}`, 'success');
    } catch (e: any) {
      setCoupon(null); setCouponErr(e.message || 'الكود مش صحيح');
    }
    setCouponBusy(false);
  };
  const removeCoupon = () => {
    setCoupon(null); setCouponInput(''); setCouponErr('');
    try { localStorage.removeItem('homex_coupon'); } catch { /* ignore */ }
  };
  // re-check when the cart changes (minimum order / percentage)
  React.useEffect(() => {
    if (couponInput && cart.length) applyCoupon(coupon?.code || couponInput, true);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [cartTotal]);
  const discount = coupon ? coupon.discount : 0;
  const shipping = coupon?.freeShipping ? 0 : shippingFee;
  const finalTotal = cartTotal - discount + shipping;

  const handleSubmitOrder = (e: React.FormEvent) => {
    e.preventDefault();

    if (!isFullName(form.name)) {
      showToast('اكتب اسمك واسم والدك', 'error');
      return;
    }
    if (!isEgyptMobile(form.phone)) {
      showToast('اكتب رقم موبايل مصري صحيح من 11 رقم، يبدأ بـ 010 أو 011 أو 012 أو 015', 'error');
      return;
    }
    if (form.altPhone && !isEgyptMobile(form.altPhone)) {
      showToast('رقم الموبايل الإضافي مش صحيح، صحّحه أو سيبه فاضي', 'error');
      return;
    }
    if (form.email && !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(form.email.trim())) {
      showToast('الإيميل مكتوب غلط', 'error');
      return;
    }

    if (!giftToBride && form.address.trim().length < 10) {
      showToast('اكتب العنوان بالتفصيل: المنطقة والشارع ورقم العمارة والدور', 'error');
      return;
    }
    if (!form.name.trim() || !form.phone.trim() || (!giftToBride && (!form.address.trim() || !form.city))) {
      showToast('اكتب الاسم والموبايل والمحافظة والعنوان', 'error');
      return;
    }

    if (form.phone.trim().length < 10) {
      showToast('يرجى كتابة رقم هاتف صحيح مكوّن من 11 رقماً', 'error');
      return;
    }

    setIsSubmitting(true);

    submitOrder({ ...form, ...({ registry: gift?.code || '', toRegistry: giftToBride } as any), couponCode: coupon?.code || '', name: form.name.trim().replace(/\s+/g, ' '), phone: normalizePhone(form.phone), altPhone: form.altPhone ? normalizePhone(form.altPhone) : '' }).then((order) => {
      setCompletedOrder(order);
      try {
        const { name, phone, altPhone, email, city, address } = form;
        if (!giftToBride) localStorage.setItem(SAVED_KEY, JSON.stringify({ name: name.trim(), phone: normalizePhone(phone), altPhone, email, city, address }));
      } catch { /* ignore */ }
      if (gift) clearGift();
      try { localStorage.removeItem('homex_coupon'); } catch { /* ignore */ }
      try { history.replaceState(null, '', `/o/${order.id}?t=${(order as any).token || ''}`); } catch { /* ignore */ }
      setIsSubmitting(false);

      // Trigger celebration confetti
      try {
        confetti({
          particleCount: 100,
          spread: 70,
          origin: { y: 0.6 }
        });
      } catch {
        // ignore if canvas not supported
      }

      showToast(`تم تأكيد طلبك بنجاح! رقم الطلب: ${order.id}`, 'success');
    }).catch((err) => {
      setIsSubmitting(false);
      showToast(err.message || 'الطلب متسجلش، جرّب تاني', 'error');
    });
  };

  const handlePrint = () => {
    window.print();
  };

  const handleWhatsAppShare = (order: Order) => {
    const text = `مرحباً، أود تأكيد طلبي من HOMEX:\nرقم الطلب: ${order.id}\nالاسم: ${order.customer.name}\nالهاتف: ${order.customer.phone}\nالعنوان: ${order.customer.city} - ${order.customer.address}\nإجمالي الطلب: ${order.total.toLocaleString('en-US')} ج.م`;
    const num = (settings.whatsapp || settings.phone || '').replace(/\D/g, '').replace(/^0/, '20');
    const url = `https://wa.me/${num}?text=${encodeURIComponent(text)}`;
    window.open(url, '_blank');
  };

  // Remember who started checking out (name + phone) so the team can follow up if they don't finish
  React.useEffect(() => {
    if (completedOrder || !cart.length || !isEgyptMobile(form.phone)) return;
    const t = setTimeout(() => {
      const token = cartToken();
      if (!token) return;
      api.post('cart-save', {
        token, name: form.name, phone: normalizePhone(form.phone), city: form.city,
        items: cart.map((i) => ({ productId: Number(i.product.id), quantity: i.quantity })),
      }).catch(() => {});
    }, 1200);
    return () => clearTimeout(t);
  }, [form.name, form.phone, form.city, cart, completedOrder]);

  // SUCCESS → Shopify-style order page (same page the confirmation email links to)
  if (completedOrder) {
    return <OrderPage code={completedOrder.id} t={(completedOrder as any).token || ''} fresh />;
  }

  // CHECKOUT FORM
  if (cart.length === 0) {
    return (
      <div className="max-w-xl mx-auto py-16 px-4 text-center space-y-4">
        <div className="w-16 h-16 rounded-full bg-slate-100 flex items-center justify-center mx-auto text-slate-400">
          <ShoppingBag className="w-8 h-8" />
        </div>
        <h2 className="text-xl font-bold text-slate-800">لا توجد منتجات في السلة لإتمام الطلب</h2>
        <p className="text-xs text-slate-500">اختر من الأجهزة المنزلية المميزة وأضفها إلى السلة أولاً</p>
        <button
          onClick={() => setCurrentView('store')}
          className="px-6 py-3 bg-amber-500 text-slate-950 font-bold rounded-xl text-sm"
        >
          تصفح الأجهزة الآن
        </button>
      </div>
    );
  }

  return (
    <div className="max-w-6xl mx-auto py-6 sm:py-10 px-4 sm:px-6 text-right">
      
      {/* Top back button */}
      <button
        onClick={() => setCurrentView('store')}
        className="mb-6 inline-flex items-center gap-2 text-xs font-bold text-slate-600 hover:text-amber-600 transition-colors"
      >
        <ArrowRight className="w-4 h-4" />
        <span>الرجوع لمتابعة التسوق</span>
      </button>

      <div className="grid grid-cols-1 lg:grid-cols-12 gap-8">
        
        {/* Customer Form */}
        <div className="lg:col-span-7 space-y-6">
          <div className="bg-white rounded-3xl border border-slate-200/90 p-6 sm:p-8 shadow-xs">
            <h1 className="text-xl font-bold text-slate-900 mb-1 flex items-center gap-2">
              <Truck className="w-5 h-5 text-amber-600" />
              <span>بيانات التوصيل والتسليم</span>
            </h1>
            <p className="text-xs text-slate-500 mb-6">يرجى كتابة عنوانك بدقة ليصلك الجهاز في أسرع وقت</p>

            {gift && (
              <div className="mb-5 rounded-2xl border-2 border-gold/40 bg-gold/5 p-4">
                <p className="font-extrabold text-ink flex items-center gap-2"><GiftIcon className="w-5 h-5 text-gold-deep" /> الطلب ده هدية لقايمة «{gift.title}»</p>
                <div className="grid grid-cols-1 gap-2 mt-3">
                  {[[true, `وصّلها لعنوان ${gift.bride || 'العروسة'}`, 'العنوان محفوظ عندنا ومش هيظهرلك'], [false, 'وصّلها لعنواني أنا', 'هتسلّمها بنفسك']].map(([v, t, d]) => (
                    <label key={String(v)} className={`flex items-start gap-3 rounded-xl border-2 p-3 cursor-pointer ${toBride === v ? 'border-gold bg-white' : 'border-line bg-white/60'}`}>
                      <input type="radio" name="giftto" className="mt-1 w-5 h-5 accent-[#f47a20]" checked={toBride === v} onChange={() => setToBride(v as boolean)} />
                      <span><b className="block text-sm text-ink">{t as string}</b><span className="text-xs text-steel">{d as string}</span></span>
                    </label>
                  ))}
                </div>
                <button type="button" onClick={() => { clearGift(); setGiftState(null); }} className="mt-2 text-xs font-bold text-steel underline">مش هدية، ده طلب عادي</button>
              </div>
            )}

            {/* What they're ordering, on phones (the full summary sits below the form there) */}
            <div className="lg:hidden mb-5 rounded-2xl bg-slate-50 border border-slate-200 p-3 space-y-2">
              {cart.map((item) => (
                <div key={item.key || item.product.id} className="flex items-center gap-3">
                  <img src={item.product.image} alt="" className="w-12 h-12 rounded-xl object-cover bg-white shrink-0" />
                  <p className="flex-1 min-w-0 text-sm font-bold text-slate-800 line-clamp-2">{item.product.name}{item.quantity > 1 ? ` × ${item.quantity}` : ''}</p>
                  <span className="font-mono font-bold text-sm text-slate-900 whitespace-nowrap">{(item.product.price * item.quantity).toLocaleString('en-US')} ج.م</span>
                </div>
              ))}
              <p className="text-xs text-slate-600 border-t border-slate-200 pt-2 flex justify-between">
                <span>الشحن</span><span className="font-bold">{shipping === 0 ? 'مجاني' : `${shipping} ج.م`}</span>
              </p>
            </div>
            {saved && (
              <div className="mb-5 rounded-2xl bg-emerald-50 border border-emerald-200 px-4 py-3 flex items-center justify-between gap-3">
                <p className="text-sm text-emerald-900"><b>أهلاً {String(saved.name || '').split(' ')[0]}</b>، بياناتك من آخر طلب جاهزة. راجعها واطلب على طول.</p>
                <button type="button" onClick={forgetMe} className="shrink-0 inline-flex items-center gap-1 text-xs font-bold text-slate-600 underline"><X className="w-3.5 h-3.5" /> مش أنا</button>
              </div>
            )}
            <form onSubmit={handleSubmitOrder} className="space-y-4">
              
              {/* Name */}
              <div>
                <label className="block text-sm font-bold text-slate-700 mb-1.5">
                  الاسم <span className="text-rose-500">*</span>
                </label>
                <input
                  type="text"
                  required
                  placeholder="مثال: أحمد محمد"
                  autoComplete="name"
                  value={form.name}
                  onChange={(e) => setForm({ ...form, name: e.target.value })}
                  className="w-full bg-slate-50 text-slate-900 text-base rounded-xl px-4 py-3.5 border border-slate-200 focus:outline-hidden focus:border-amber-500 focus:bg-white"
                />
              </div>

              {/* Phone */}
              <div>
                <div>
                  <label className="block text-sm font-bold text-slate-700 mb-1.5">
                    رقم الهاتف المحمول <span className="text-rose-500">*</span>
                  </label>
                  <input
                    type="tel"
                    inputMode="numeric"
                    autoComplete="tel"
                    required
                    placeholder="01012345678"
                    value={form.phone}
                    onChange={(e) => setForm({ ...form, phone: e.target.value })}
                    className="w-full bg-slate-50 text-slate-900 text-base rounded-xl px-4 py-3.5 border border-slate-200 focus:outline-hidden focus:border-amber-500 focus:bg-white font-mono"
                  />
                </div>
              </div>

              {/* Honeypot: hidden from people, bots fill it and get rejected */}
              <input id="hp-website" name="website" type="text" tabIndex={-1} autoComplete="off" aria-hidden="true"
                style={{ position: 'absolute', width: 1, height: 1, overflow: 'hidden', clipPath: 'inset(50%)', opacity: 0, pointerEvents: 'none' }} defaultValue="" />

              {/* Governorate / City (not needed when the gift goes to the bride's saved address) */}
              {!giftToBride && (<>
              <div>
                <label className="block text-sm font-bold text-slate-700 mb-1.5">
                  المحافظة <span className="text-rose-500">*</span>
                </label>
                <select
                  value={form.city}
                  onChange={(e) => setForm({ ...form, city: e.target.value })}
                  className="w-full bg-slate-50 text-slate-900 text-base rounded-xl px-4 py-3.5 border border-slate-200 focus:outline-hidden focus:border-amber-500 focus:bg-white"
                >
                  <option value="" disabled>اختار المحافظة</option>
                  {EGYPT_GOVERNORATES.map(gov => (
                    <option key={gov} value={gov}>{gov}</option>
                  ))}
                </select>
              </div>

              {/* Detailed Address */}
              <div>
                <label className="block text-sm font-bold text-slate-700 mb-1.5">
                  العنوان بالتفصيل (اسم الشارع، رقم العقار، الدور، الشقة) <span className="text-rose-500">*</span>
                </label>
                <textarea
                  required
                  rows={2}
                  placeholder="مثال: شارع النصر، عمارة 15، الدور الثالث، شقة 6 بجوار مسجد السلام"
                  value={form.address}
                  onChange={(e) => setForm({ ...form, address: e.target.value })}
                  className="w-full bg-slate-50 text-slate-900 text-sm rounded-xl px-4 py-2.5 border border-slate-200 focus:outline-hidden focus:border-amber-500 focus:bg-white resize-none"
                />
              </div>

              </>)}

              {/* Optional extras, folded so the form looks short */}
              <div className="rounded-2xl border border-slate-200">
                <button type="button" onClick={() => setMoreOpen((v) => !v)} aria-expanded={moreOpen}
                  className="w-full flex items-center justify-between gap-2 px-4 py-3.5 text-sm font-bold text-slate-700">
                  <span>عايز تضيف رقم تاني، إيميل، ملاحظة أو كود خصم؟</span>
                  <ChevronDown className={`w-4 h-4 shrink-0 transition-transform ${moreOpen ? 'rotate-180' : ''}`} />
                </button>
                {moreOpen && (
                  <div className="px-4 pb-4 space-y-4 border-t border-slate-100 pt-4">
                    <div>
                      <label className="block text-sm font-bold text-slate-700 mb-1.5">
                        رقم هاتف إضافي / واتساب (اختياري)
                      </label>
                      <input
                        type="tel"
                        placeholder="01123456789"
                        value={form.altPhone}
                        onChange={(e) => setForm({ ...form, altPhone: e.target.value })}
                        className="w-full bg-slate-50 text-slate-900 text-base rounded-xl px-4 py-3.5 border border-slate-200 focus:outline-hidden focus:border-amber-500 focus:bg-white font-mono"
                      />
                    </div>
              {/* Email (optional) — for the order confirmation */}
                    <div>
                      <label className="block text-sm font-bold text-slate-700 mb-1.5">
                        الإيميل <span className="text-slate-400 font-normal">(اختياري — هيوصلك عليه تأكيد الطلب وتفاصيله)</span>
                      </label>
                      <input
                        type="email"
                        inputMode="email"
                        autoComplete="email"
                        dir="ltr"
                        placeholder="name@gmail.com"
                        value={form.email || ''}
                        onChange={(e) => setForm({ ...form, email: e.target.value.trim() })}
                        className="w-full bg-slate-50 text-slate-900 text-base rounded-xl px-4 py-3.5 border border-slate-200 focus:outline-hidden focus:border-amber-500 focus:bg-white text-left"
                      />
                    </div>

              {/* Delivery notes */}
                    <div>
                      <label className="block text-sm font-bold text-slate-700 mb-1.5">
                        ملاحظات أو مواعيد مفضلة للتوصيل (اختياري)
                      </label>
                      <input
                        type="text"
                        placeholder="مثال: التوصيل بعد الساعة 3 عصراً، أو الاتصال مسبقاً"
                        value={form.notes}
                        onChange={(e) => setForm({ ...form, notes: e.target.value })}
                        className="w-full bg-slate-50 text-slate-900 text-base rounded-xl px-4 py-3.5 border border-slate-200 focus:outline-hidden focus:border-amber-500 focus:bg-white"
                      />
                    </div>

                    <div className="lg:hidden">
            {/* Coupon */}
                      <div className="">
                        {coupon ? (
                          <div className="flex items-center justify-between gap-2 bg-emerald-50 border border-emerald-200 rounded-xl px-3 py-2.5 text-sm">
                            <span className="font-bold text-emerald-800">✓ {coupon.label} <span dir="ltr" className="font-mono">({coupon.code})</span></span>
                            <button type="button" onClick={removeCoupon} className="text-xs text-slate-500 underline">شيل الكود</button>
                          </div>
                        ) : (
                          <>
                            <label htmlFor="coupon" className="block text-sm font-bold text-slate-700 mb-1.5">عندك كود خصم؟</label>
                            <div className="flex gap-2">
                              <input id="coupon-m" dir="ltr" value={couponInput} onChange={(e) => { setCouponInput(e.target.value.toUpperCase()); setCouponErr(''); }}
                                onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); applyCoupon(); } }}
                                placeholder="CODE" className="flex-1 min-w-0 bg-slate-50 text-slate-900 rounded-xl px-3 py-2.5 border border-slate-200 focus:outline-hidden focus:border-amber-500 font-mono uppercase" />
                              <button type="button" onClick={() => applyCoupon()} disabled={!couponInput.trim() || couponBusy}
                                className="shrink-0 px-4 rounded-xl bg-slate-900 text-white text-sm font-bold disabled:opacity-40">{couponBusy ? '...' : 'طبّق'}</button>
                            </div>
                            {couponErr && <p className="text-xs text-red-600 mt-1.5">{couponErr}</p>}
                          </>
                        )}
                      </div>

                    </div>
                  </div>
                )}
              </div>

              {/* Payment Method Selector */}
              <div className="pt-2">
                <label className="block text-xs font-bold text-slate-700 mb-2">طريقة الدفع:</label>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  {payOptions.map((opt) => (
                    <label
                      key={opt.id}
                      className={`p-4 rounded-2xl border-2 flex items-center gap-3 cursor-pointer transition-all ${
                        form.paymentMethod === opt.id ? 'border-amber-500 bg-amber-50/50 text-amber-950 font-bold' : 'border-slate-200 hover:border-slate-300'
                      }`}
                    >
                      <input
                        type="radio"
                        name="paymentMethod"
                        checked={form.paymentMethod === opt.id}
                        onChange={() => setForm({ ...form, paymentMethod: opt.id })}
                        className="text-amber-600 focus:ring-amber-500"
                      />
                      <div className="w-9 h-9 rounded-xl bg-amber-100 text-amber-700 flex items-center justify-center shrink-0">
                        {opt.id === 'cod' ? <Banknote className="w-5 h-5" /> : <CreditCard className="w-5 h-5" />}
                      </div>
                      <div>
                        <span className="text-xs font-bold block">{opt.title}</span>
                        <span className="text-[10px] text-slate-500" dir="auto">{opt.sub}</span>
                      </div>
                    </label>
                  ))}
                </div>
              </div>

              {/* Reassurance just before the last step */}
              <div className="flex flex-wrap items-center justify-center gap-x-4 gap-y-1.5 text-[13px] font-bold text-slate-600">
                <span className="inline-flex items-center gap-1.5"><ShieldCheck className="w-4 h-4 text-emerald-600" /> ضمان على الجهاز</span>
                <span className="inline-flex items-center gap-1.5"><RotateCcw className="w-4 h-4 text-amber-600" /> استبدال لو فيه عيب</span>
                {form.paymentMethod === 'cod' && <span className="inline-flex items-center gap-1.5"><Banknote className="w-4 h-4 text-slate-700" /> تدفع لما تستلم</span>}
              </div>
              {/* Submit CTA: stays on screen while they fill the form (phones), with the final total on it */}
              <div className="sticky bottom-0 z-10 -mx-6 sm:-mx-8 px-6 sm:px-8 pt-3 pb-[max(12px,env(safe-area-inset-bottom))] bg-white/95 backdrop-blur border-t border-slate-100 lg:static lg:mx-0 lg:px-0 lg:border-0 lg:bg-transparent lg:pb-0">
              <button
                type="submit"
                disabled={isSubmitting}
                className="w-full py-4 bg-amber-500 hover:bg-amber-400 active:scale-98 text-slate-950 font-black rounded-2xl shadow-xl shadow-amber-500/20 transition-all flex items-center justify-center gap-2 text-lg disabled:opacity-50"
              >
                {isSubmitting ? (
                  <span>{form.paymentMethod === 'card' ? 'بنحوّلك لصفحة الدفع...' : 'جاري تأكيد وتسجيل الطلب...'}</span>
                ) : (
                  <>
                    <span>{form.paymentMethod === 'card' ? 'ادفع' : 'تأكيد الطلب'} ({finalTotal.toLocaleString('en-US')} ج.م)</span>
                    <ArrowLeft className="w-5 h-5" />
                  </>
                )}
              </button>
              </div>

              <p className="text-[11px] text-slate-500 text-center leading-relaxed">
                بتأكيد الطلب انت موافق على <a href="/p/terms" target="_blank" className="underline">الشروط والأحكام</a> و<a href="/p/returns" target="_blank" className="underline">سياسة الاسترجاع</a> و<a href="/p/privacy" target="_blank" className="underline">سياسة الخصوصية</a>.
              </p>
            </form>
          </div>
        </div>

        {/* Order Summary Sidebar */}
        <div className="lg:col-span-5 space-y-4">
          <div className="bg-white rounded-3xl border border-slate-200/90 p-6 shadow-xs space-y-4">
            <h2 className="text-base font-bold text-slate-900 border-b border-slate-100 pb-3 flex items-center justify-between">
              <span>ملخص السلة</span>
              <span className="text-xs text-slate-500 font-normal">({cart.length} أجهزة)</span>
            </h2>

            {/* Cart Items list */}
            <div className="divide-y divide-slate-100 max-h-80 overflow-y-auto space-y-2">
              {cart.map((item) => (
                <div key={item.key || item.product.id} className="pt-2 flex items-center gap-3 text-xs">
                  <img
                    src={item.product.image}
                    alt={item.product.name}
                    className="w-14 h-14 rounded-xl object-cover bg-slate-100 shrink-0"
                  />
                  <div className="flex-1">
                    <p className="font-bold text-slate-800 line-clamp-1">{item.product.name}</p>
                    <p className="text-[11px] text-slate-500 font-mono">
                      {item.product.price.toLocaleString('en-US')} ج.م × {item.quantity}
                    </p>
                  </div>
                  <span className="font-mono font-bold text-slate-900">
                    {(item.product.price * item.quantity).toLocaleString('en-US')} ج.م
                  </span>
                </div>
              ))}
            </div>

            {/* Coupon */}
            <div className="pt-4 border-t border-slate-200">
              {coupon ? (
                <div className="flex items-center justify-between gap-2 bg-emerald-50 border border-emerald-200 rounded-xl px-3 py-2.5 text-sm">
                  <span className="font-bold text-emerald-800">✓ {coupon.label} <span dir="ltr" className="font-mono">({coupon.code})</span></span>
                  <button type="button" onClick={removeCoupon} className="text-xs text-slate-500 underline">شيل الكود</button>
                </div>
              ) : (
                <>
                  <label htmlFor="coupon" className="block text-sm font-bold text-slate-700 mb-1.5">عندك كود خصم؟</label>
                  <div className="flex gap-2">
                    <input id="coupon" dir="ltr" value={couponInput} onChange={(e) => { setCouponInput(e.target.value.toUpperCase()); setCouponErr(''); }}
                      onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); applyCoupon(); } }}
                      placeholder="CODE" className="flex-1 min-w-0 bg-slate-50 text-slate-900 rounded-xl px-3 py-2.5 border border-slate-200 focus:outline-hidden focus:border-amber-500 font-mono uppercase" />
                    <button type="button" onClick={() => applyCoupon()} disabled={!couponInput.trim() || couponBusy}
                      className="shrink-0 px-4 rounded-xl bg-slate-900 text-white text-sm font-bold disabled:opacity-40">{couponBusy ? '...' : 'طبّق'}</button>
                  </div>
                  {couponErr && <p className="text-xs text-red-600 mt-1.5">{couponErr}</p>}
                </>
              )}
            </div>

            {/* Calculation details */}
            <div className="pt-4 border-t border-slate-200 space-y-2 text-xs text-slate-600">
              <div className="flex justify-between">
                <span>المجموع الفرعي:</span>
                <span className="font-mono font-bold">{cartTotal.toLocaleString('en-US')} ج.م</span>
              </div>
              {discount > 0 && (
                <div className="flex justify-between text-emerald-700 font-bold">
                  <span>خصم ({coupon!.code}):</span>
                  <span className="font-mono">- {discount.toLocaleString('en-US')} ج.م</span>
                </div>
              )}
              <div className="flex justify-between">
                <span>تكلفة الشحن والتوصيل:</span>
                <span className="font-mono font-bold text-emerald-600">
                  {shipping === 0 ? 'شحن مجاني' : `${shipping} ج.م`}
                </span>
              </div>
              <div className="flex justify-between text-base font-black text-slate-900 pt-2 border-t border-slate-200">
                <span>الإجمالي النهائي:</span>
                <span className="font-mono text-amber-600">{finalTotal.toLocaleString('en-US')} ج.م</span>
              </div>
            </div>

            {/* Trust highlights */}
            <div className="bg-slate-50 rounded-2xl p-3.5 space-y-2 text-[11px] text-slate-600 border border-slate-200">
              <div className="flex items-center gap-2">
                <ShieldCheck className="w-4 h-4 text-emerald-600" />
                <span>ضمان على كل جهاز ومراكز صيانة معتمدة</span>
              </div>
              <div className="flex items-center gap-2">
                <Truck className="w-4 h-4 text-amber-600" />
                <span>شحن لكل محافظات مصر مع شركات شحن موثوقة</span>
              </div>
            </div>

          </div>
        </div>

      </div>
    </div>
  );
};
