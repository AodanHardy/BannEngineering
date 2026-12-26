((Drupal, once) => {
  const desktopQuery = window.matchMedia("(min-width: 48rem)");

  Drupal.behaviors.bannMercuryHeaderNavigation = {
    attach(context) {
      once("bann-mercury-header-navigation", ".site-header__navigation", context).forEach((navigation) => {
        const toggle = navigation.querySelector(".site-header__menu-toggle");
        const menu = navigation.querySelector(".site-header__menu");

        if (!toggle || !menu) {
          return;
        }

        const setOpen = (open, returnFocus = false) => {
          const expanded = !desktopQuery.matches && open;
          const labelText = expanded ? toggle.dataset.labelOpen : toggle.dataset.labelClosed;

          navigation.dataset.menuEnhanced = "true";
          navigation.dataset.menuOpen = String(expanded);
          toggle.hidden = false;
          toggle.setAttribute("aria-expanded", String(expanded));
          toggle.setAttribute("aria-label", labelText);

          if (returnFocus) {
            toggle.focus();
          }
        };

        setOpen(false);

        toggle.addEventListener("click", () => {
          setOpen(toggle.getAttribute("aria-expanded") !== "true");
        });

        navigation.addEventListener("keydown", (event) => {
          if (event.key === "Escape" && toggle.getAttribute("aria-expanded") === "true") {
            event.preventDefault();
            setOpen(false, true);
          }
        });

        navigation.addEventListener("focusout", () => {
          window.setTimeout(() => {
            if (!navigation.contains(document.activeElement)) {
              setOpen(false);
            }
          }, 0);
        });

        desktopQuery.addEventListener("change", () => setOpen(false));
      });
    },
  };
})(Drupal, once);
