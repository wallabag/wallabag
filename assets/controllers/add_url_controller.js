import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
  static outlets = ['topbar'];

  open() {
    this.topbarOutlet.showAddUrl();
  }
}
