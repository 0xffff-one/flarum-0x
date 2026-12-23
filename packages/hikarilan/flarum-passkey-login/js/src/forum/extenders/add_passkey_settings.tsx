import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import type UserSecurityPage from 'flarum/forum/components/UserSecurityPage';
import ItemList from 'flarum/common/utils/ItemList';
import Mithril from 'mithril';

type Page = typeof UserSecurityPage;
const mounted = new WeakSet<Page>();

function mount(PageClass: Page) {
  if (mounted.has(PageClass)) return;
  mounted.add(PageClass);
  extend(PageClass.prototype, 'settingsItems', function (items: ItemList<Mithril.Children>) {
    if (this.user !== app.session.user) {
      return;
    }

    items.add('passkeys', <PasskeySettingsLoader />, 5);
  });
}

class PasskeySettingsLoader {
  private component: any = null;
  private loading = false;

  view() {
    if (!this.component && !this.loading) {
      this.loading = true;
      import('../components/PasskeySettings').then(({ default: component }) => {
        this.component = component;
        this.loading = false;
        m.redraw();
      });
    }
    return this.component ? this.component.component() : null;
  }
}

export default function addPasskeySettings() {
  const id = 'forum/components/UserSecurityPage';
  const { flarum } = window as unknown as Window & {
    flarum: {
      reg?: { onLoad(scope: string, name: string, callback: typeof mount): void };
      core: { compat: Record<string, Page> };
    };
  };
  if (flarum.reg?.onLoad) {
    flarum.reg.onLoad('core', id, mount);
  } else {
    mount(flarum.core.compat[id]);
  }
}
