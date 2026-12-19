import PasskeyButton from './PasskeyButton';
import { validatePasskeyCredential } from '../hooks/passkey';

export default class LoginWithPasskeyButton extends PasskeyButton {
  static initAttrs(attrs: any) {
    super.initAttrs(attrs);

    attrs.className = `Button Button--primary Button--block LogInButton`;

    attrs.onclick = async () => {
      await validatePasskeyCredential();
    };
  }
}
