/**
 * Frontend of the checkout blocks:
 * - "stdd/ship-date": slot tiles, like checkout.js in the classic checkout,
 * - "stdd/ship-date-row": selected slot in the order summary, like review_row() in the classic checkout.
 * They share the selected date through a small wp.data store (tiles write, the row reads).
 *
 * The date goes to the Store API with setExtensionData, together with 'rendered' (the block was visible). The server has
 * the final say, see STDD_Checkout_Blocks::validate_and_save(). Slots follow the cart rate (cfg.methods["method:instance"],
 * otherwise cfg.tiles).
 * New slots come with a cart update when the server refused the date, and with an order limit (cfg.refresh) after any
 * rejected order or a method change; a selected day that is no longer free is unselected.
 * No build step, so wp.element.createElement instead of JSX.
 */
(function (wc, wp) {
  'use strict';

  var el = wp.element.createElement;
  var useState = wp.element.useState;
  var useEffect = wp.element.useEffect;
  var useRef = wp.element.useRef;
  var useSelect = wp.data.useSelect;
  var useDispatch = wp.data.useDispatch;
  var cfg = wc.wcSettings.getSetting('stdd-ship-date_data', null);
  var ERROR_ID = 'stdd-ship-date';

  if (!cfg) {
    return;
  }

  var STORE = 'stdd/ship-date';
  wp.data.register(wp.data.createReduxStore(STORE, {
    reducer: function (state, action) {
      state = state || { shipDate: '' };
      return 'SET_SHIP_DATE' === action.type ? { shipDate: action.shipDate } : state;
    },
    actions: {
      setShipDate: function (shipDate) {
        return { type: 'SET_SHIP_DATE', shipDate: shipDate };
      }
    },
    selectors: {
      getShipDate: function (state) {
        return state.shipDate;
      }
    }
  }));

  function nowS() {
    return Math.floor((Date.now() + (cfg.nowOffset || 0)) / 1000);
  }

  /** All slots of a shipping method ("flat_rate:3"). A method without its own hours gets the global ones. */
  function tilesFor(method) {
    return (cfg.methods && cfg.methods[method]) || cfg.tiles;
  }

  /** First cfg.count free slots whose cutoff has not passed. */
  function openTiles(now, method) {
    return tilesFor(method).filter(function (tile) {
      return !tile.full && tile.cutoff > now;
    }).slice(0, cfg.count);
  }

  /** The open slots with the full days (disabled) before the last of them, like STDD_Checkout::visible_tiles(). */
  function shownTiles(now, method) {
    var open = openTiles(now, method);
    var last = open.length ? open[open.length - 1].value : '';
    return tilesFor(method).filter(function (tile) {
      return tile.cutoff > now && (tile.full ? tile.value < last : tile.value <= last);
    });
  }

  /** Shipping method selected in the cart (first package): "method_id:instance_id" or ''. */
  function selectedMethod(select) {
    var packages = select('wc/store/cart').getShippingRates() || [];
    var rate = packages[0] && (packages[0].shipping_rates || []).filter(function (r) { return r.selected; })[0];
    return rate ? rate.method_id + ':' + rate.instance_id : '';
  }

  function label(tile) {
    return tile.label || tile.main;
  }

  /** {slot} of the "not available" message: the ship date, as in the message from the server. */
  function shipLabel(tile) {
    return tile.ship || label(tile);
  }

  /** Whether the server refused the selected date in the last attempt: the notice carries the error code. */
  function dateRefused() {
    return ['wc/cart', 'wc/checkout'].some(function (context) {
      return (wp.data.select('core/notices').getNotices(context) || []).some(function (notice) {
        return notice.id === 'stdd_slot_unavailable';
      });
    });
  }

  /** Current slots from the server into cfg. Resolves also when the request fails. */
  function refreshSlots() {
    return wc.blocksCheckout.extensionCartUpdate({ namespace: 'stdd', data: {} }).then(function (cart) {
      var data = cart && cart.extensions && cart.extensions.stdd;
      if (data && data.tiles) {
        Object.keys(data).forEach(function (key) {
          cfg[key] = data[key];
        });
      }
    }, function () {});
  }

  function findTile(method, value) {
    return tilesFor(method).filter(function (tile) { return tile.value === value; })[0];
  }

  /**
   * No free day left: the block says so, and the checkout's banner about the rejected day would be a second message
   * about the same thing.
   */
  function dropUnavailableBanner(chosen) {
    var text = (cfg.unavailable || '').split('{slot}').join(chosen);
    var decoder = document.createElement('textarea');
    // WooCommerce puts the error of a rejected order in the cart context, others in the checkout one
    ['wc/cart', 'wc/checkout'].forEach(function (context) {
      (wp.data.select('core/notices').getNotices(context) || []).forEach(function (notice) {
        decoder.innerHTML = notice.content;
        if (decoder.value === text) {
          wp.data.dispatch('core/notices').removeNotice(notice.id, context);
        }
      });
    });
  }

  /** The state with a day that is no longer free unselected, or null when the selected day is still fine. */
  function withoutTaken(prev, method) {
    var now = nowS();
    var tile = prev.value ? findTile(method, prev.value) : null;
    // A passed cutoff is the timer's business.
    if (!prev.value || (tile && (!tile.full || tile.cutoff <= now))) {
      return null;
    }
    return { now: now, value: '', notice: (cfg.unavailable || '').split('{slot}').join(prev.ship || prev.value) };
  }

  function ShipDate(props) {
    var setExtensionData = props.checkoutExtensionData.setExtensionData;
    var visible = useSelect(function (select) {
      return select('wc/store/cart').getNeedsShipping() && !select('wc/store/checkout').prefersCollection();
    }, []);
    var validation = useDispatch('wc/store/validation');
    var store = useDispatch(STORE);
    // A string, not the error object: useSelect compares results and an object would re-render every time
    var errorText = useSelect(function (select) {
      var error = select('wc/store/validation').getValidationError(ERROR_ID);
      return error && !error.hidden ? error.message : '';
    }, []);

    var method = useSelect(selectedMethod, []);
    var methodRef = useRef(method);
    var initial = openTiles(nowS(), method);
    var state = useState({ now: nowS(), value: cfg.preselect && initial.length ? initial[0].value : '', notice: '' });
    var current = state[0];
    var setCurrent = state[1];
    var tiles = openTiles(current.now, method);
    // The ship date of the selected day, kept for a message after it has gone from the data
    var selected = current.value ? findTile(method, current.value) : null;
    var shipRef = useRef('');
    shipRef.current = selected ? shipLabel(selected) : shipRef.current;
    var fetching = useRef(false);
    var submitting = useSelect(function (select) {
      var checkout = select('wc/store/checkout');
      return checkout.isBeforeProcessing() || checkout.isProcessing() || checkout.isAfterProcessing();
    }, []);
    var failed = useSelect(function (select) {
      return select('wc/store/checkout').hasError();
    }, []);
    var wasSubmitting = useRef(false);
    // Set when a refresh unselects the day: "Choose ..." waits for the customer's next try
    var quiet = useRef(false);

    // New slots, then unselect the chosen day if it is taken; otherwise the given change
    function refreshThen(checkedMethod, change) {
      var chosen = shipRef.current;
      fetching.current = true;
      refreshSlots().then(function () {
        fetching.current = false;
        if (chosen && !openTiles(nowS(), methodRef.current).length) {
          dropUnavailableBanner(chosen);
        }
        setCurrent(function (prev) {
          var taken = withoutTaken({ value: prev.value, ship: chosen }, checkedMethod);
          quiet.current = quiet.current || !!taken;
          return taken || (change ? change(prev) : { now: nowS(), value: prev.value, notice: prev.notice });
        });
      });
    }

    // After a rejected order the checkout shows every validation error at once, also the one added by unselecting the
    // day. Hide that one: the notice under the tiles already gives the reason. Placing the order shows it again.
    useEffect(function () {
      if (errorText && quiet.current) {
        quiet.current = false;
        validation.hideValidationError(ERROR_ID);
      }
    }, [errorText]);

    // A rejected order: the day may have just filled up or closed. The error message of the checkout stays.
    useEffect(function () {
      var ended = wasSubmitting.current && !submitting;
      wasSubmitting.current = submitting;
      if (ended && failed && (cfg.refresh || dateRefused())) {
        refreshThen(methodRef.current);
      }
    }, [submitting, failed]);

    // Shipping method change: keep the selection if possible, otherwise move to the nearest slot with a notice
    useEffect(function () {
      var prevMethod = methodRef.current;
      methodRef.current = method;
      if (prevMethod === method) {
        return;
      }
      var move = function (prev) {
        var now = nowS();
        var open = openTiles(now, method);
        if (!prev.value) {
          return prev;
        }
        var old = findTile(prevMethod, prev.value);
        // Same visible slot first (e.g. same delivery date from another ship date), then same ship date: no notice
        var same = (old && open.filter(function (tile) { return label(tile) === label(old); })[0]) ||
          open.filter(function (tile) { return tile.value === prev.value; })[0];
        if (same) {
          return { now: now, value: same.value, notice: '' };
        }
        return {
          now: now,
          value: open.length ? open[0].value : '',
          notice: open.length && old && cfg.moved
            ? cfg.moved.split('{slot}').join(label(old)).split('{next_slot}').join(label(open[0]))
            : ''
        };
      };
      if (cfg.refresh) {
        // Taken for the previous method means full, not "not for this method"
        refreshThen(prevMethod, move);
      } else {
        setCurrent(move);
      }
    }, [method]);

    useEffect(function () {
      var timer = setInterval(function () {
        if (fetching.current) {
          return;
        }
        setCurrent(function (prev) {
          var now = nowS();
          var open = openTiles(now, methodRef.current);
          var still = !prev.value || open.some(function (tile) { return tile.value === prev.value; });
          if (still) {
            return prev.now === now ? prev : { now: now, value: prev.value, notice: prev.notice };
          }
          var closed = tilesFor(methodRef.current).filter(function (tile) { return tile.value === prev.value; })[0];
          return {
            now: now,
            value: open.length ? open[0].value : '',
            // tile.label: the default large text, regardless of custom tile texts
            notice: open.length && closed
              ? cfg.closed.split('{slot}').join(closed.label || closed.main).split('{next_slot}').join(open[0].label || open[0].main)
              : ''
          };
        });
      }, 1000);
      return function () { clearInterval(timer); };
    }, []);

    useEffect(function () {
      setExtensionData('stdd', 'rendered', visible);
      setExtensionData('stdd', 'ship_date', visible ? current.value : '');
      store.setShipDate(visible ? current.value : '');

      if (visible && !current.value) {
        var errors = {};
        errors[ERROR_ID] = { message: cfg.choose, hidden: true };
        validation.setValidationErrors(errors);
      } else {
        validation.clearValidationError(ERROR_ID);
      }
    }, [visible, current.value]);

    if (!visible) {
      return null;
    }

    var style = cfg.accent ? { '--stdd-accent': cfg.accent } : undefined;

    if (!tiles.length) {
      return el('p', { className: 'stdd-checkout__empty' }, cfg.empty);
    }

    return el('fieldset', { className: 'stdd-checkout wc-block-components-checkout-step', style: style },
      el('legend', { className: 'stdd-checkout__legend' },
        cfg.label, ' ', el('abbr', { className: 'required', title: cfg.required }, '*')
      ),
      el('div', { className: 'stdd-checkout__tiles' }, shownTiles(current.now, method).map(function (tile) {
        var checked = !tile.full && tile.value === current.value;
        return el('label', { key: tile.value, className: 'stdd-tile' + (tile.full ? ' stdd-tile--full' : '') + (checked ? ' is-checked' : '') },
          el('input', {
            type: 'radio',
            className: 'stdd-tile__input',
            name: 'stdd_ship_date',
            value: tile.value,
            checked: checked,
            disabled: !!tile.full,
            'aria-label': tile.aria,
            onChange: function () {
              quiet.current = false;
              setCurrent({ now: nowS(), value: tile.value, notice: '' });
            }
          }),
          el('span', { className: 'stdd-tile__main' }, tile.main),
          tile.sub ? el('span', { className: 'stdd-tile__sub' }, tile.sub) : null,
          tile.status ? el('span', { className: 'stdd-tile__status' }, tile.status) : null
        );
      })),
      current.notice ? el('p', { className: 'stdd-checkout__notice', role: 'status', 'aria-live': 'polite' }, current.notice) : null,
      errorText ? el('p', { className: 'wc-block-components-validation-error', role: 'alert' }, errorText) : null
    );
  }

  /** Summary rows of a method (ship date => [ship, delivery]). A method without its own hours gets the global ones. */
  function rowsFor(method) {
    return (cfg.methodRows && cfg.methodRows[method]) || cfg.rows;
  }

  /**
   * Summary row, only when the tiles block is on the page, visible and has a selected date.
   * Follows the cart method: the same ship date can have another delivery date there.
   */
  function ShipDateRow() {
    var shipDate = useSelect(function (select) {
      return select(STORE).getShipDate();
    }, []);
    var method = useSelect(selectedMethod, []);
    var lines = cfg.reviewRow && shipDate ? rowsFor(method)[shipDate] : null;

    if (!lines) {
      return null;
    }

    return el(wc.blocksCheckout.TotalsItem, {
      className: 'wc-block-components-totals-wrapper stdd-review',
      label: cfg.label,
      value: el('span', null, lines[0], lines[1] ? el('br') : null, lines[1] || null)
    });
  }

  wc.blocksCheckout.registerCheckoutBlock({
    metadata: { name: 'stdd/ship-date-row', parent: ['woocommerce/checkout-order-summary-totals-block'] },
    component: ShipDateRow,
    force: false
  });

  wc.blocksCheckout.registerCheckoutBlock({
    metadata: { name: 'stdd/ship-date', parent: ['woocommerce/checkout-fields-block'] },
    component: ShipDate,
    // Not forced: WooCommerce appends forced blocks below the place order button and they can't be removed.
    // PHP inserts it into the checkout page once, see STDD_Checkout_Blocks::maybe_insert_block().
    force: false
  });
})(window.wc, window.wp);
