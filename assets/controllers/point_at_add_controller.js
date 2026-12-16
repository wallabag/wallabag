import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
  static targets = ['line', 'head'];

  connect() {
    this.align();
    document.fonts.ready.then(() => this.align());
  }

  align() {
    const icon = document.querySelector('.toggle-add-url i').getBoundingClientRect();
    const { left, width } = this.element.getBoundingClientRect();

    if (!icon.width || !width) {
      return;
    }

    const tip = icon.left + (icon.width / 2) - left;

    const start = width / 2;

    this.lineTarget.setAttribute('d', `M ${start} 70 C ${start} 30, ${tip} 60, ${tip} 4`);
    this.headTarget.setAttribute('d', `M ${tip - 8} 13 L ${tip} 3 L ${tip + 8} 13`);
  }
}
