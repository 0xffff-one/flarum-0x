import PasskeyButton from './PasskeyButton';
import { createPasskeyCredential } from '../hooks/passkey';

export default class AddPasskeyButton extends PasskeyButton {
  static initAttrs(attrs: any) {
    super.initAttrs(attrs);

    attrs.className = `Button`;

    attrs.onclick = async () => {
      await createPasskeyCredential();
    };
  }
}
