/**
 * Ship Today & Delivery Dates for WooCommerce: ship date tiles in the classic checkout.
 *
 * Selecting a tile refreshes the order review. When a cutoff passes on an open page the tile goes, the next slot joins
 * and the selection moves to the nearest slot with a notice. With method schedules or an order limit the
 * #stdd-checkout-data fragment brings new tiles: after a method change, or after a rejected order, when a day has filled
 * up. A selected day that is no longer free is unselected, the customer chooses again. The server has the final say when the order is placed. Full days (tile.full)
 * are disabled tiles between the free ones.
 */
(function ($) {
  'use strict';

  function nowS(cfg) {
    return Math.floor((Date.now() + (cfg.nowOffset || 0)) / 1000);
  }

  /** The first cfg.count free tiles whose cutoff has not passed. */
  function freeTiles(cfg, now) {
    return (cfg.tiles || []).filter(function (tile) { return !tile.full && tile.cutoff > now; }).slice(0, cfg.count);
  }

  /** Full days shown with them: the ones before the last free tile, like STDD_Checkout::visible_tiles(). */
  function fullTiles(cfg, now) {
    var free = freeTiles(cfg, now);
    var last = free.length ? free[free.length - 1].value : '';
    return (cfg.tiles || []).filter(function (tile) { return tile.full && tile.cutoff > now && tile.value < last; });
  }

  /** Adds and removes full days, without touching the ones already in place. */
  function syncFull($tiles, cfg, now) {
    var wanted = fullTiles(cfg, now);
    var values = wanted.map(function (tile) { return tile.value; });

    $tiles.children('.stdd-tile--full').each(function () {
      var value = $(this).find('.stdd-tile__input').val();
      if (values.indexOf(value) === -1) {
        $(this).remove();
      }
    });
    wanted.forEach(function (tile) {
      var $all = $tiles.children('.stdd-tile');
      var has = $all.filter(function () { return $(this).find('.stdd-tile__input').val() === tile.value; }).length;
      if (has) return;
      var $next = $all.filter(function () { return $(this).find('.stdd-tile__input').val() > tile.value; }).first();
      if ($next.length) {
        $next.before(buildTile(tile));
      } else {
        $tiles.append(buildTile(tile));
      }
    });
  }

  function buildTile(tile) {
    var label = document.createElement('label');
    var input = document.createElement('input');
    var main = document.createElement('span');

    label.className = tile.full ? 'stdd-tile stdd-tile--full' : 'stdd-tile';
    input.disabled = !!tile.full;
    input.type = 'radio';
    input.className = 'stdd-tile__input';
    input.name = 'stdd_ship_date';
    input.value = tile.value;
    input.setAttribute('data-cutoff', tile.cutoff);
    input.setAttribute('aria-label', tile.aria);
    main.className = 'stdd-tile__main';
    main.textContent = tile.main;

    label.appendChild(input);
    label.appendChild(main);
    // Empty second line = no element, same as the PHP markup
    if (tile.sub) {
      var sub = document.createElement('span');
      sub.className = 'stdd-tile__sub';
      sub.textContent = tile.sub;
      label.appendChild(sub);
    }
    // "3 places left" or "Fully booked"
    if (tile.status) {
      var status = document.createElement('span');
      status.className = 'stdd-tile__status';
      status.textContent = tile.status;
      label.appendChild(status);
    }

    return label;
  }

  function syncChecked($fs) {
    $fs.find('.stdd-tile').each(function () {
      $(this).toggleClass('is-checked', $(this).find('.stdd-tile__input').prop('checked'));
    });
  }

  // tile.label: the default large text, regardless of custom tile texts
  function slotLabel(cfg, value) {
    var tile = (cfg.tiles || []).filter(function (t) { return t.value === value; })[0];
    return tile ? (tile.label || tile.main) : value;
  }

  /** {slot} of the "not available" message: the ship date, as in the message from the server. */
  function slotShip(cfg, value) {
    var tile = (cfg.tiles || []).filter(function (t) { return t.value === value; })[0];
    return tile ? (tile.ship || tile.label || tile.main) : value;
  }

  function showNotice($fs, text) {
    $fs.find('.stdd-checkout__notice').text(text).prop('hidden', !text);
  }

  // From #stdd-checkout-data (method schedules only), otherwise from the data-stdd-checkout attribute
  function readConfig($fs) {
    var $data = $fs.find('.stdd-checkout__data');
    try {
      return JSON.parse($data.length ? $data.text() : $fs.attr('data-stdd-checkout'));
    } catch (e) {
      return null;
    }
  }

  /** What the tiles show, to notice new data from the server. */
  function signature(cfg) {
    return JSON.stringify((cfg.tiles || []).map(function (t) {
      return [t.value, !!t.full, t.main, t.sub, t.status, t.aria];
    }));
  }

  /** Rebuilds the tiles from the data and returns the free ones. */
  function render($fs, cfg) {
    var $tiles = $fs.find('.stdd-checkout__tiles');
    var now = nowS(cfg);
    var open = freeTiles(cfg, now);

    $fs.data('stnCfg', cfg);
    $tiles.empty();
    open.forEach(function (tile) {
      $tiles.append(buildTile(tile));
    });
    syncFull($tiles, cfg, now);

    return open;
  }

  function check($fs, value) {
    $fs.find('.stdd-tile__input').filter(function () { return this.value === value; }).prop('checked', true);
  }

  function sayUnavailable($fs, cfg, label) {
    showNotice($fs, (cfg.unavailable || '').split('{slot}').join(label));
  }

  /** The data may change the tiles: with an order limit (refresh), or asked for after a refused date (forced). */
  function changeable(cfg) {
    return !!(cfg && (cfg.refresh || cfg.forced));
  }

  /** Same method, new data: days filled up or freed, numbers of places changed. */
  function applyTiles($fs, cfg) {
    var prev = $fs.data('stnCfg');
    var prevValue = $fs.find('.stdd-tile__input:checked').val();
    var open = render($fs, cfg);

    if (!open.length) {
      showNotice($fs, cfg.empty || '');
    } else if (prevValue) {
      var old = (prev.tiles || []).filter(function (t) { return t.value === prevValue; })[0];
      if (open.some(function (t) { return t.value === prevValue; })) {
        check($fs, prevValue);
      } else if (old && old.cutoff <= nowS(cfg)) {
        // Its cutoff has passed: the same as on a page that was just waiting
        check($fs, open[0].value);
        showNotice($fs, cfg.closed.split('{slot}').join(slotLabel(prev, prevValue)).split('{next_slot}').join(open[0].label || open[0].main));
        $(document.body).trigger('update_checkout');
      } else {
        sayUnavailable($fs, cfg, slotShip(prev, prevValue));
      }
    }
    syncChecked($fs);
  }

  function applyMethod($fs, cfg) {
    var prev = $fs.data('stnCfg');
    var prevValue = $fs.find('.stdd-tile__input:checked').val();
    var $tiles = $fs.find('.stdd-checkout__tiles');
    var open = render($fs, cfg);

    if (!open.length) {
      showNotice($fs, cfg.empty || '');
      return;
    }

    // The day filled up: not the method's fault, and the customer chooses again
    if (prevValue && cfg.gone === prevValue) {
      sayUnavailable($fs, cfg, slotShip(prev || cfg, prevValue));
      syncChecked($fs);
      return;
    }

    // Same visible slot first (e.g. same delivery date from another ship date), then same ship date: no notice
    var prevLabel = prevValue ? slotLabel(prev || cfg, prevValue) : '';
    var same = open.filter(function (tile) { return prevLabel && (tile.label || tile.main) === prevLabel; })[0] ||
      open.filter(function (tile) { return tile.value === prevValue; })[0];
    showNotice($fs, '');
    if (same) {
      $tiles.find('.stdd-tile__input').filter(function () { return this.value === same.value; }).prop('checked', true);
      if (same.value !== prevValue) {
        $(document.body).trigger('update_checkout');
      }
    } else if (prevValue) {
      $tiles.find('.stdd-tile__input:enabled').first().prop('checked', true);
      showNotice($fs, (cfg.moved || '')
        .split('{slot}').join(prevLabel)
        .split('{next_slot}').join(open[0].label || open[0].main));
      $(document.body).trigger('update_checkout');
    }
    syncChecked($fs);
  }

  function refresh($fs) {
    var cfg = $fs.data('stnCfg');
    var now = nowS(cfg);
    var $tiles = $fs.find('.stdd-checkout__tiles');
    var closedValue = null;

    $tiles.find('.stdd-tile').each(function () {
      var $input = $(this).find('.stdd-tile__input');
      if (parseInt($input.attr('data-cutoff'), 10) <= now) {
        if ($input.prop('checked')) {
          closedValue = $input.val();
        }
        $(this).remove();
      }
    });

    var present = $tiles.find('.stdd-tile__input').map(function () {
      return this.value;
    }).get();

    (cfg.tiles || []).forEach(function (tile) {
      if (!tile.full && $tiles.children('.stdd-tile:not(.stdd-tile--full)').length < cfg.count && tile.cutoff > now && present.indexOf(tile.value) === -1) {
        $tiles.append(buildTile(tile));
        present.push(tile.value);
      }
    });
    syncFull($tiles, cfg, now);

    if (closedValue !== null) {
      var $first = $tiles.find('.stdd-tile__input:enabled').first();
      if ($first.length) {
        $first.prop('checked', true);
        showNotice($fs, cfg.closed
          .split('{slot}').join(slotLabel(cfg, closedValue))
          .split('{next_slot}').join(slotLabel(cfg, $first.val())));
      }
      $(document.body).trigger('update_checkout');
    }

    syncChecked($fs);
  }

  function init() {
    $('.stdd-checkout[data-stdd-checkout]').each(function () {
      var $fs = $(this);
      var cfg = readConfig($fs);

      if (!cfg) return;

      if ($fs.data('stnInit')) {
        // Another shipping method means other slots
        if ((cfg.method || '') !== (($fs.data('stnCfg') || {}).method || '')) {
          applyMethod($fs, cfg);
        } else if (changeable(cfg) && signature(cfg) !== signature($fs.data('stnCfg'))) {
          applyTiles($fs, cfg);
        }
        return;
      }

      $fs.data('stnInit', true);
      $fs.data('stnCfg', cfg);
      refresh($fs);
      setInterval(function () {
        refresh($fs);
      }, 1000);
    });
  }

  $(document).on('change', '.stdd-tile__input', function () {
    var $fs = $(this).closest('.stdd-checkout');
    syncChecked($fs);
    showNotice($fs, '');
    $(document.body).trigger('update_checkout');
  });

  $(init);
  $(document.body).on('updated_checkout', function () {
    init();
    $('input[name="stdd_refresh"]').remove();
  });
  // Fetch the tiles again after a rejected order: with a limit always (a day may have just filled up), without one only
  // when the server refused the date (closed or excluded meanwhile). The error message stays.
  $(document.body).on('checkout_error', function (event, message) {
    var $fs = $('.stdd-checkout[data-stdd-checkout]');
    var limit = $fs.filter(function () { return !!($(this).data('stnCfg') || {}).refresh; }).length > 0;
    var refused = String(message || '').indexOf('data-stdd-unavailable') !== -1;
    if (!$fs.length || (!limit && !refused)) {
      return;
    }
    if (refused) {
      // Without a limit the server sends no tiles unless asked, and there may be no element to put them in
      if (!$fs.find('.stdd-checkout__data').length) {
        $fs.append('<script type="application/json" id="stdd-checkout-data" class="stdd-checkout__data">{}</scr' + 'ipt>');
      }
      $fs.append('<input type="hidden" name="stdd_refresh" value="1">');
    }
    $(document.body).trigger('update_checkout');
  });
})(jQuery);
