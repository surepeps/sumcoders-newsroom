/* Sumcoders Newsroom ⇄ Google Ad Manager (GPT), with optional Prebid header bidding. Slots are found in the page
   ([data-fn-gam]), get unique IDs here, and are defined with a desktop/phone size mapping. */
(function () {
	'use strict';
	var C = window.EditorialOSGAM;
	if (!C) return;
	var els = Array.prototype.slice.call(document.querySelectorAll('[data-fn-gam]'));
	if (!els.length) return;
	var parse = function (s) { try { return JSON.parse(s) || []; } catch (e) { return []; } };
	var wide = window.matchMedia ? matchMedia('(min-width: 768px)').matches : window.innerWidth >= 768;
	var units = els.map(function (el, i) {
		el.id = 'fn-gam-' + el.getAttribute('data-fn-gam') + '-' + i;
		var desk = parse(el.getAttribute('data-sizes')), mob = parse(el.getAttribute('data-msizes'));
		return { el: el, id: el.id, slot: el.getAttribute('data-fn-gam'), path: el.getAttribute('data-path'), desk: desk, mob: mob };
	});

	window.googletag = window.googletag || { cmd: [] };
	var slots = [];
	googletag.cmd.push(function () {
		var pub = googletag.pubads();
		units.forEach(function (u) {
			var all = u.desk.concat(u.mob.filter(function (s) { return JSON.stringify(u.desk).indexOf(JSON.stringify(s)) < 0; }));
			var s = googletag.defineSlot(u.path, all, u.id);
			if (!s) return;
			var map = googletag.sizeMapping().addSize([768, 0], u.desk).addSize([0, 0], u.mob).build();
			s.defineSizeMapping(map).setTargeting('editorialos_slot', u.slot).addService(pub);
			u.gpt = s;
			slots.push(s);
		});
		Object.keys(C.targeting || {}).forEach(function (k) { pub.setTargeting(k, C.targeting[k]); });
		if (C.npa) { try { pub.setPrivacySettings({ nonPersonalizedAds: true }); } catch (e) {} }
		if (C.collapse) pub.collapseEmptyDivs();
		if (C.single) pub.enableSingleRequest();
		if (C.lazy && pub.enableLazyLoad) pub.enableLazyLoad({ fetchMarginPercent: 200, renderMarginPercent: 100, mobileScaling: 2 });
		if (C.prebid) pub.disableInitialLoad(); // Prebid asks the bidders first, then refreshes
		googletag.enableServices();
		units.forEach(function (u) { if (u.gpt) googletag.display(u.id); });
	});

	if (!C.prebid) return;

	// Prebid: one ad unit per slot div, bidders from settings ("*" applies to every slot).
	var P = C.prebid, sent = false;
	window.pbjs = window.pbjs || { que: [] };
	function adServer() {
		if (sent) return;
		sent = true;
		googletag.cmd.push(function () {
			pbjs.que.push(function () {
				try { pbjs.setTargetingForGPTAsync(); } catch (e) {}
				googletag.pubads().refresh(slots);
			});
		});
	}
	pbjs.que.push(function () {
		var adUnits = [];
		units.forEach(function (u) {
			var bids = (P.bidders[u.slot] || []).concat(P.bidders['*'] || []);
			var sizes = (wide ? u.desk : u.mob).filter(function (s) { return s !== 'fluid'; });
			if (bids.length && sizes.length) adUnits.push({ code: u.id, mediaTypes: { banner: { sizes: sizes } }, bids: bids });
		});
		if (!adUnits.length) { adServer(); return; }
		try { pbjs.setConfig(P.config || {}); } catch (e) {}
		pbjs.addAdUnits(adUnits);
		pbjs.requestBids({ timeout: P.timeout || 1000, bidsBackHandler: adServer });
	});
	setTimeout(adServer, (P.timeout || 1000) + 800); // failsafe: never hold ads back for a slow bidder
})();
