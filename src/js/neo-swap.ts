/**
 * Neo Swap — fetch-and-swap result updates for designed filter UIs.
 *
 * Components whose filters are views_filter props render option links, chip
 * links and GET mini-forms whose URLs are real, shareable filter states. This
 * behavior upgrades those interactions in place: fetch the destination URL (a
 * normal full page render), extract the same component's subtree by its
 * data-neo-uuid, swap it, push the URL into history. JS-off — or any fetch
 * problem — falls back to exactly the navigation that would have happened
 * anyway; the server output is byte-identical either way.
 *
 * Opt-in per component:
 *  - root element: data-neo-uuid="{{ neoUuid }}" (Alchemist provides the
 *    value) plus data-neo-swap;
 *  - component.yml: libraryOverrides: dependencies: [neo_alchemist/swap].
 *
 * Interception is automatic from there. A same-origin link whose PATH equals
 * the current path is by definition a filter/chip/pager interaction — it only
 * changes the query string — while card links lead elsewhere and fall through
 * untouched. GET forms whose action resolves to the current path (the
 * checkbox/search mini-forms) are intercepted the same way. Opt any control
 * out with data-no-swap.
 *
 * A control OUTSIDE a component can drive it by naming it: when the URL's
 * fragment is the id of a swap boundary's root (`?category=media#gallery`
 * and a component rendered with id="gallery"), that boundary is swapped
 * wherever the link sits: category tiles at the top of a page filtering a
 * grid further down. The visitor is taken to the component at once and focus
 * lands in it when the update arrives, which is what the plain link does
 * without JS. A fragment link that leaves the query unchanged only moves the
 * visitor, so it stays a native jump; a fragment naming anything other than
 * a boundary root (a heading anchor inside one) is never intercepted.
 *
 * After a swap, Drupal behaviors are detached from the old subtree and
 * attached to the new one (component JS re-initializes), and Alpine picks the
 * new tree up through its own MutationObserver. Focus is restored to the
 * same-named control — a visitor typing in the search box keeps their caret.
 * A checkbox or radio is matched by its value as well, since every option
 * of a filter shares one name.
 * An element marked data-neo-swap-announce (the "12 results" counter) feeds a
 * polite live region so the update is announced to screen readers.
 *
 * Load more: a control marked data-neo-swap-append (the link itself, or an
 * element wrapping it) whose href is the next page APPENDS instead of
 * replacing. The next page is fetched, the rows inside its
 * data-neo-swap-items container are added to the live one, and the control
 * is replaced by the response's own (gone on the last page). Rows already on
 * screen are never re-rendered, so they keep their state and do not replay
 * their reveal. The URL is left alone: a listing page renders one page of
 * rows, so recording "page 3" would make a refresh show page 3 alone. JS-off
 * the href is ordinary paging.
 */
(function (Drupal, once, drupalSettings) {

  const BOUNDARY = '[data-neo-swap][data-neo-uuid]';
  const ITEMS = '[data-neo-swap-items]';
  const APPEND = '[data-neo-swap-append]';
  const FOCUSABLE =
    'a[href], button:not([disabled]), input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

  let controller: AbortController | null = null;
  let liveRegion: HTMLElement | null = null;
  let historyInstalled = false;

  /**
   * The polite live region announcing swaps, created on first use.
   */
  const getLiveRegion = (): HTMLElement => {
    if (!liveRegion) {
      liveRegion = document.createElement('div');
      liveRegion.setAttribute('aria-live', 'polite');
      liveRegion.setAttribute('class', 'visually-hidden');
      document.body.appendChild(liveRegion);
    }
    return liveRegion;
  };

  const getUuid = (boundary: Element): string =>
    boundary.getAttribute('data-neo-uuid') || '';

  /**
   * The first element matching `selector` that belongs to `boundary` itself,
   * not to a swap component nested inside it.
   */
  const own = (boundary: Element, selector: string): HTMLElement | null => {
    for (const element of Array.from(boundary.querySelectorAll<HTMLElement>(selector))) {
      if (element.closest(BOUNDARY) === boundary) {
        return element;
      }
    }
    return null;
  };

  /**
   * Announces text through the polite live region.
   */
  const announce = (text: string): void => {
    const region = getLiveRegion();
    region.textContent = '';
    requestAnimationFrame(() => {
      region.textContent = text;
    });
  };

  /**
   * Ensures the current history entry carries swap state before the first
   * push, so Back to the landing state also swaps instead of doing nothing.
   */
  const installHistory = (uuid: string): void => {
    if (!historyInstalled) {
      historyInstalled = true;
      history.replaceState({ neoSwap: uuid }, '', location.href);
    }
  };

  const prefersReducedMotion = (): boolean =>
    window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;

  /**
   * The swap boundary a URL's fragment names, if any.
   *
   * Only a boundary ROOT counts. A fragment pointing inside a component (a
   * heading anchor, a result) is an ordinary in-page jump, and taking it over
   * would turn every such link into a fetch.
   */
  const fragmentBoundary = (url: URL): HTMLElement | null => {
    if (url.hash.length < 2) {
      return null;
    }
    let id: string;
    try {
      id = decodeURIComponent(url.hash.slice(1));
    }
    catch {
      return null;
    }
    const target = document.getElementById(id);
    return target && target.matches(BOUNDARY) ? target : null;
  };

  /**
   * Fetches a filter-state URL and swaps the boundary's subtree in place.
   *
   * `reveal` is set when the control that asked for the swap sits outside the
   * boundary: the visitor is scrolled to the component straight away (it is
   * somewhere else on the page) and focus moves into it once it is replaced,
   * since the control they used is no longer where the results are.
   */
  const swap = (boundary: HTMLElement, url: string, push: boolean, reveal = false): void => {
    const uuid = getUuid(boundary);
    if (!uuid) {
      window.location.assign(url);
      return;
    }
    controller?.abort();
    controller = new AbortController();

    boundary.setAttribute('aria-busy', 'true');
    boundary.classList.add('neo-swap-loading');

    if (reveal) {
      // Start moving now: the visitor sees the component dim while it loads
      // rather than waiting on a page that has not visibly reacted.
      boundary.scrollIntoView({
        behavior: prefersReducedMotion() ? 'auto' : 'smooth',
        block: 'start',
      });
    }

    // Focus restoration: a visitor typing in the search box keeps their place.
    const active = document.activeElement as HTMLElement | null;
    const focusName =
      active && boundary.contains(active) ? active.getAttribute('name') : null;
    // A checkbox or radio shares its name with every option of its filter,
    // so the value tells them apart: without it focus lands on the first
    // option, not the one the visitor just toggled.
    const focusValue =
      active instanceof HTMLInputElement && ['checkbox', 'radio'].includes(active.type)
        ? active.value
        : null;

    fetch(url, {
      signal: controller.signal,
      credentials: 'same-origin',
      headers: { Accept: 'text/html' },
    })
      .then((response) => {
        if (!response.ok) {
          throw new Error(`HTTP ${response.status}`);
        }
        return response.text().then((html) => ({ html, finalUrl: response.url || url }));
      })
      .then(({ html, finalUrl }) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const fresh = doc.querySelector<HTMLElement>(
          `[data-neo-uuid="${CSS.escape(uuid)}"]`
        );
        if (!fresh) {
          throw new Error('Swap boundary missing from response');
        }

        Drupal.detachBehaviors(boundary, drupalSettings, 'unload');
        boundary.replaceWith(fresh);
        Drupal.attachBehaviors(fresh, drupalSettings);

        if (push) {
          // fetch() never sends a fragment, so the response URL has none.
          // Carry the requested one over: the history entry then matches
          // what the plain link would have produced without JS.
          const pushed = new URL(finalUrl, location.href);
          if (!pushed.hash) {
            pushed.hash = new URL(url, location.href).hash;
          }
          installHistory(uuid);
          history.pushState({ neoSwap: uuid }, '', pushed.href);
        }

        // Everything below is decoration on an already-successful swap. It
        // must never reach the outer catch — falling back to a hard
        // navigation over a focus or announce hiccup would reload a page
        // that is already correct.
        try {
          if (focusName) {
            // :not([type="hidden"]) matters: sibling mini-forms carry each
            // other's values as hidden inputs with the SAME name, and those
            // can precede the visible control in DOM order.
            const byName = `[name="${CSS.escape(focusName)}"]:not([type="hidden"])`;
            const target =
              (focusValue !== null
                ? fresh.querySelector<HTMLElement>(
                    `${byName}[value="${CSS.escape(focusValue)}"]`
                  )
                : null) || fresh.querySelector<HTMLElement>(byName);
            if (target) {
              target.focus();
              if (
                target instanceof HTMLInputElement &&
                ['text', 'search', 'url', 'tel', 'password'].includes(target.type)
              ) {
                const end = target.value.length;
                target.setSelectionRange(end, end);
              }
            }
          }

          // Announce the update; the component may mark its results counter.
          announce(
            fresh.querySelector('[data-neo-swap-announce]')?.textContent?.trim() ||
            Drupal.t('Results updated')
          );

          if (reveal) {
            // The control that triggered this is elsewhere on the page, so
            // keyboard and screen reader users would otherwise be left
            // there. Focus without scrolling: the visitor is already on
            // their way here.
            if (!fresh.hasAttribute('tabindex')) {
              fresh.setAttribute('tabindex', '-1');
            }
            fresh.focus({ preventScroll: true });
          }
          // A pager click far down the page must not leave the visitor
          // staring at nothing; otherwise never touch scroll.
          else if (fresh.getBoundingClientRect().top < 0) {
            fresh.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
        }
        catch {
          // Cosmetics only; the swap stands.
        }
      })
      .catch((error: unknown) => {
        if (error instanceof DOMException && error.name === 'AbortError') {
          return;
        }
        // Any failure degrades to the navigation that would have happened
        // without this behavior. Never a dead UI.
        window.location.assign(url);
      });
  };

  /**
   * Fetches the next page and appends its rows to the boundary's own.
   *
   * `control` is the data-neo-swap-append element (the link or its wrapper).
   * Without an items container on both sides there is nothing to append to,
   * so it degrades to an ordinary swap of the next page, as a pager does.
   */
  const append = (boundary: HTMLElement, control: HTMLElement, url: string): void => {
    const uuid = getUuid(boundary);
    const items = own(boundary, ITEMS);
    if (!uuid || !items) {
      swap(boundary, url, true);
      return;
    }
    controller?.abort();
    controller = new AbortController();

    const settle = (): void => {
      boundary.removeAttribute('aria-busy');
      control.classList.remove('neo-swap-loading');
      control.removeAttribute('aria-disabled');
    };
    boundary.setAttribute('aria-busy', 'true');
    control.classList.add('neo-swap-loading');
    control.setAttribute('aria-disabled', 'true');
    // The control is about to be replaced or removed; if focus is on it, it
    // has to go somewhere deliberate rather than falling back to <body>.
    const hadFocus = control.contains(document.activeElement);

    fetch(url, {
      signal: controller.signal,
      credentials: 'same-origin',
      headers: { Accept: 'text/html' },
    })
      .then((response) => {
        if (!response.ok) {
          throw new Error(`HTTP ${response.status}`);
        }
        return response.text();
      })
      .then((html) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const fresh = doc.querySelector<HTMLElement>(
          `[data-neo-uuid="${CSS.escape(uuid)}"]`
        );
        const freshItems = fresh ? own(fresh, ITEMS) : null;
        if (!fresh || !freshItems) {
          throw new Error('Append container missing from response');
        }

        const added = Array.from(freshItems.children) as HTMLElement[];
        added.forEach((row) => items.appendChild(row));
        const next = own(fresh, APPEND);
        if (next) {
          control.replaceWith(next);
        }
        else {
          control.remove();
        }
        settle();
        added.forEach((row) => Drupal.attachBehaviors(row, drupalSettings));
        if (next) {
          Drupal.attachBehaviors(next, drupalSettings);
        }

        // Decoration on an already-successful append: never let it reach the
        // catch below and turn into a page load.
        try {
          if (hadFocus && added.length) {
            const first = added[0];
            const target = first.matches(FOCUSABLE)
              ? first
              : first.querySelector<HTMLElement>(FOCUSABLE);
            if (target) {
              target.focus();
            }
            else {
              first.setAttribute('tabindex', '-1');
              first.focus();
            }
          }
          announce(
            Drupal.formatPlural(added.length, '1 more result loaded', '@count more results loaded')
          );
        }
        catch {
          // Cosmetics only; the rows are in.
        }
      })
      .catch((error: unknown) => {
        if (error instanceof DOMException && error.name === 'AbortError') {
          // A newer request (a filter change) took over; it replaces the
          // whole component, but leave this one usable in the meantime.
          settle();
          return;
        }
        window.location.assign(url);
      });
  };

  /**
   * A link is swappable when it can only be a filter-state change: same
   * origin, same path — only the query differs. Card links lead elsewhere.
   */
  const swappableLink = (link: HTMLAnchorElement): URL | null => {
    const href = link.getAttribute('href') || '';
    if (!href || href.startsWith('#') || link.target === '_blank') {
      return null;
    }
    if (link.closest('[data-no-swap]')) {
      return null;
    }
    let url: URL;
    try {
      url = new URL(link.href, location.href);
    }
    catch {
      return null;
    }
    if (url.origin !== location.origin || url.pathname !== location.pathname) {
      return null;
    }
    return url;
  };

  const onClick = (event: MouseEvent): void => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
      return;
    }
    const link = (event.target as Element).closest?.('a[href]') as HTMLAnchorElement | null;
    if (!link) {
      return;
    }
    const url = swappableLink(link);
    if (!url) {
      return;
    }
    // Load more: the next page's rows join the ones already shown.
    const control = link.closest(APPEND) as HTMLElement | null;
    const owner = control?.closest(BOUNDARY) as HTMLElement | null;
    if (control && owner) {
      event.preventDefault();
      append(owner, control, url.href);
      return;
    }
    // A fragment naming a boundary picks the boundary, wherever the link is;
    // otherwise the link drives the component it sits in, if any.
    const named = fragmentBoundary(url);
    const boundary = named || (link.closest(BOUNDARY) as HTMLElement | null);
    if (!boundary) {
      return;
    }
    // Same query: nothing the component shows would change, so this is only
    // a jump to it. The browser does that better than a refetch.
    if (named && url.search === location.search) {
      return;
    }
    event.preventDefault();
    swap(boundary, url.href, true, !boundary.contains(link));
  };

  const onSubmit = (event: SubmitEvent): void => {
    if (event.defaultPrevented) {
      return;
    }
    const form = event.target as HTMLFormElement;
    if (!form.closest || form.method.toLowerCase() !== 'get' || form.closest('[data-no-swap]')) {
      return;
    }
    let url: URL;
    try {
      url = new URL(form.action || location.href, location.href);
    }
    catch {
      return;
    }
    if (url.origin !== location.origin || url.pathname !== location.pathname) {
      return;
    }
    // Same rule as links: an action whose fragment names a boundary targets
    // it from anywhere; otherwise the form drives the component it sits in.
    const boundary =
      fragmentBoundary(url) || (form.closest(BOUNDARY) as HTMLElement | null);
    if (!boundary) {
      return;
    }
    const params = new URLSearchParams();
    new FormData(form).forEach((value, name) => {
      if (typeof value === 'string') {
        params.append(name, value);
      }
    });
    url.search = params.toString();
    event.preventDefault();
    swap(boundary, url.href, true, !boundary.contains(form));
  };

  const onPopState = (event: PopStateEvent): void => {
    if (!event.state || !(event.state as { neoSwap?: string }).neoSwap) {
      return;
    }
    const uuid = (event.state as { neoSwap: string }).neoSwap;
    const boundary =
      document.querySelector<HTMLElement>(`[data-neo-swap][data-neo-uuid="${CSS.escape(uuid)}"]`) ||
      document.querySelector<HTMLElement>(BOUNDARY);
    if (boundary) {
      swap(boundary, location.href, false);
    }
    else {
      window.location.reload();
    }
  };

  Drupal.behaviors.neoSwap = {
    attach(context: HTMLElement) {
      // One set of delegated listeners for the whole page: they survive swaps
      // (the replaced subtree needs no rebinding) and cover every boundary.
      once('neo-swap', 'html', context).forEach(() => {
        document.addEventListener('click', onClick);
        document.addEventListener('submit', onSubmit);
        window.addEventListener('popstate', onPopState);
      });
    },
  };

})(Drupal, once, drupalSettings);
