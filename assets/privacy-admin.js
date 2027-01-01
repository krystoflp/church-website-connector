/* Private WordPress screens. No requests, embedded media or persistent visitor storage. */
(() => {
  "use strict";
  const root = document.getElementById("cwc-privacy");
  if (!root) return;
  const find = (selector) => root.querySelector(selector);
  const each = (selector, fn) => root.querySelectorAll(selector).forEach(fn);
  const deadline = find("#cw-deadline");
  const apply = find('[value="apply"]');
  function invalidate(message = deadline.dataset.changed) {
    if (!apply?.isConnected) return;
    const focused = document.activeElement === apply;
    apply.remove();
    deadline.textContent = message;
    if (focused) deadline.focus();
  }
  const bus =
    typeof BroadcastChannel === "function"
      ? new BroadcastChannel("cwc-privacy-review")
      : null;
  if (bus) {
    if (apply) bus.onmessage = () => invalidate();
    if (find(".cw-message")) bus.postMessage("refresh");
  }
  if (apply) {
    const remaining = Math.max(
      0,
      Number(deadline.dataset.seconds) * 1000 - performance.now(),
    );
    setTimeout(() => invalidate(deadline.dataset.expired), remaining);
    window.addEventListener("pageshow", (e) => {
      if (e.persisted) invalidate();
    });
  }
  const deletion = find("#cw-forget");
  if (deletion) {
    const keep = deletion.querySelector("button[type=button]");
    const summary = deletion.querySelector("summary");
    const reset = () => deletion.querySelector("form").reset();
    keep.hidden = false;
    summary.addEventListener("click", reset);
    keep.onclick = () => {
      reset();
      deletion.open = false;
      summary.focus();
    };
  }
  const scope = find("#cw-scope");
  if (scope) {
    const count = find("#cw-count");
    const update = () => {
      const used = Array.from(scope.value).length;
      const { limit, error, used: label } = count.dataset;
      const excess = used > Number(limit);
      scope.setCustomValidity(excess ? error : "");
      count.textContent =
        label + " " + used + " / " + limit + (excess ? " · " + error : "");
    };
    scope.addEventListener("input", update);
    update();
  }
  const editor =
    find("#cw-edit")?.closest("form") || find("#cw-scope")?.closest("form");
  let dirty = false;
  if (editor) {
    editor.addEventListener("input", (e) => {
      if (e.target.type !== "search") dirty = true;
    });
    editor.addEventListener("submit", () => {
      dirty = false;
    });
    window.addEventListener("beforeunload", (e) => {
      if (!dirty) return;
      e.preventDefault();
      e.returnValue = true;
    });
  }
  each(".cw-provider", (group) => {
    const toggle = group.querySelector("input");
    const panel = group.querySelector("div");
    const update = () => {
      panel.hidden = !toggle.checked;
      toggle.setAttribute("aria-expanded", String(toggle.checked));
    };
    toggle.addEventListener("change", update);
    update();
  });
  each(".cw-entry", (entry) => {
    const input = entry.querySelector("input,textarea");
    input.setAttribute("aria-describedby", entry.querySelector("p").id);
  });
  each(".cw-error", (error) => {
    const input = find("#cw-" + error.id.slice(6));
    if (!input) return;
    input.setAttribute("aria-invalid", "true");
    const help = input.getAttribute("aria-describedby");
    input.setAttribute(
      "aria-describedby",
      help ? error.id + " " + help : error.id,
    );
  });
  find(".cw-message")?.focus();
  each(
    ".cw-message a",
    (link) => (link.onclick = () => find(link.hash)?.focus()),
  );
  each(".cw-pages", (group) => {
    const filter = group.querySelector("input[type=search]");
    filter.hidden = false;
    filter.addEventListener("keydown", (e) => {
      if (e.key === "Enter") e.preventDefault();
    });
    const clear = group.querySelector("[data-clear]");
    const result = group.querySelector("[role=status]");
    const items = group.querySelectorAll(
      '.cw-picker label,option[value]:not([value=""])',
    );
    const update = () => {
      const term = filter.value.trim().toLocaleLowerCase();
      let matches = 0,
        selected = 0;
      items.forEach((item) => {
        const chosen = item.selected || item.querySelector("input")?.checked;
        const match = item.textContent.toLocaleLowerCase().includes(term);
        if (match) matches++;
        if (chosen) selected++;
        item.hidden = !chosen && !match;
      });
      clear.hidden = !filter.value;
      const labels = result.dataset;
      result.textContent =
        (matches ? labels.matches + " " + matches : labels.empty) +
        " · " +
        labels.selected +
        " " +
        selected;
    };
    filter.addEventListener("input", update);
    group.addEventListener("change", update);
    clear.onclick = () => {
      filter.value = "";
      filter.focus();
      update();
    };
    update();
  });
  const suggestion = find("[data-example]");
  if (suggestion) {
    const text = find("#cw-essential");
    const update = () => {
      suggestion.hidden = !!text.value;
    };
    update();
    text.oninput = update;
    suggestion.onclick = () => {
      text.value = suggestion.dataset.example;
      text.dispatchEvent(new Event("input", { bubbles: true }));
      text.focus();
    };
    const picker = find("input[type=color]"),
      colour = find("#cw-colour"),
      result = find("#cw-contrast");
    picker.parentNode.hidden = false;
    const contrast = () => {
      const hex = colour.value.trim();
      if (!/^#[a-f\d]{6}$/i.test(hex)) {
        result.textContent = result.dataset.poor;
        return;
      }
      picker.value = hex;
      const [r, g, b] = hex
        .slice(1)
        .match(/../g)
        .map((c) => {
          const n = parseInt(c, 16) / 255;
          return n <= 0.04045 ? n / 12.92 : ((n + 0.055) / 1.055) ** 2.4;
        });
      const ratio = 1.05 / (0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05);
      result.textContent =
        ratio.toFixed(2) +
        " : 1 · " +
        (/^#(?:[0-6][a-f\d]){3}$/i.test(hex)
          ? result.dataset.good
          : result.dataset.poor);
    };
    picker.oninput = () => {
      colour.value = picker.value;
      contrast();
    };
    colour.oninput = contrast;
    contrast();
  }
  const sim = find("#cw-simulator");
  if (!sim) return;
  const size = find("#cw-size"),
    visit = find("#cw-visit"),
    device = find("#cw-device");
  size.onchange = () =>
    device.classList.toggle("cw-phone", !!size.selectedIndex);
  each("#cw-device a", (a) => a.setAttribute("href", "#cw-details"));
  if (!visit) return;
  const strip = find("[data-strip]"),
    settings = find("[data-editor]");
  const choices = Array.from(root.querySelectorAll("[data-purpose]"));

  const status = find("#cw-device [role=status]");
  const temporary = settings.querySelector("[data-temporary]");
  temporary.textContent = sim.dataset.temporaryLabel + "0";
  // No saved visit yet is different from an explicit refusal (an empty set).
  let saved = null,
    current = new Set(),
    opener;

  function announceSelection() {
    const count = device.querySelectorAll(
      '[data-item][data-state="once"]',
    ).length;
    temporary.textContent = sim.dataset.temporaryLabel + count;
    if (visit.selectedIndex !== 3 || saved === null) {
      status.textContent = count ? temporary.textContent : "";
      return;
    }
    const names = choices
      .filter((box) => saved.has(box.dataset.purpose))
      .map((box) => box.parentElement.textContent.trim());
    const selection =
      names.join(", ") ||
      (count
        ? strip
          ? visit.dataset.refused
          : visit.dataset.noGrants
        : visit.dataset.none);
    status.textContent =
      visit.dataset.saved +
      " " +
      selection +
      (count ? " · " + temporary.textContent : "");
  }

  function itemState(item, state, focus = false) {
    const active = state === "allowed" || state === "once";
    item.dataset.state = state;
    item.querySelector("[data-mock]").hidden = !active;
    item.querySelector("[data-example-action=Remove]").hidden = !active;
    item.querySelector("[data-example-action=Load]").hidden =
      state !== "prompt";
    item.querySelector("[data-example-action=Off]").hidden = state !== "prompt";
    item.querySelector("[data-example-action=Show]").hidden =
      state !== "dismissed";
    if (focus) item.querySelector("button:not([hidden])").focus();
  }

  function checkChoices() {
    choices.forEach((box) => {
      box.checked = current.has(box.dataset.purpose);
    });
  }

  function startVisit() {
    const index = visit.selectedIndex;
    current = new Set(
      index === 1
        ? choices.map((box) => box.dataset.purpose)
        : index === 3
          ? saved
          : [],
    );
    if (strip)
      strip.hidden =
        index === 1 || index === 2 || (index === 3 && saved !== null);
    settings.hidden = true;
    status.textContent = "";
    temporary.textContent = sim.dataset.temporaryLabel + "0";
    checkChoices();
    each("[data-item]", (item) =>
      itemState(item, current.has(item.dataset.item) ? "allowed" : "prompt"),
    );
  }
  visit.onchange = startVisit;
  each("[data-example-action]", (button) => {
    button.onclick = () => {
      const action = button.dataset.exampleAction;
      itemState(
        button.closest("[data-item]"),
        action === "Load" ? "once" : action === "Show" ? "prompt" : "dismissed",
        true,
      );
      announceSelection();
    };
  });
  each(
    "[data-act]",
    (button) =>
      (button.onclick = () => {
        const op = button.dataset.act;
        if (op === "edit") {
          opener = button;
          checkChoices();
          settings.hidden = false;
          settings.querySelector("h2").focus();
          return;
        }
        if (op === "cancel") {
          settings.hidden = true;
          opener?.focus();
          return;
        }
        if (op === "yes" || op === "no") {
          // The analytics strip does not change one-off maps or videos.
          if (op === "yes") current.add("analytics");
          else current.delete("analytics");
        } else {
          const next = new Set();
          choices.forEach((box) => {
            if (op === "accept" || (op === "save" && box.checked))
              next.add(box.dataset.purpose);
          });
          each("[data-item]", (item) => {
            const key = item.dataset.item;
            if (!next.has(key)) itemState(item, "prompt");
            else if (!current.has(key) && item.dataset.state !== "once")
              itemState(item, "allowed");
          });
          current = next;
        }
        saved = new Set(current);
        visit.selectedIndex = 3;
        if (strip) strip.hidden = true;
        settings.hidden = true;
        checkChoices();
        announceSelection();
        find("[data-act=edit]:not([data-strip] *)").focus();
      }),
  );
  settings.onkeydown = (e) => {
    if (e.key === "Escape") find("[data-act=cancel]").click();
  };
  startVisit();
})();
